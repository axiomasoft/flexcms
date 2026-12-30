<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use Closure;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectLedger;
use FlexCMS\Foundation\Context\Contracts\ProviderEffectRecovery;
use FlexCMS\Foundation\Context\Contracts\ScopeAdmission;
use FlexCMS\Foundation\Context\Contracts\StoredWorkRunner;
use FlexCMS\Foundation\Context\Data\AttemptEvidence;
use FlexCMS\Foundation\Context\Data\ProviderAttempt;
use FlexCMS\Foundation\Context\Data\ProviderObservation;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\Enums\ProviderObservationKind;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Foundation\Context\Exceptions\ScopeStale;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Laravel\ReferenceWrites;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Webhooks\Contracts\WebhookEgressPolicy;
use FlexCMS\Webhooks\Contracts\WebhookHttpTransport;
use FlexCMS\Webhooks\Contracts\WebhookSigner;
use FlexCMS\Webhooks\Data\WebhookDelivery;
use FlexCMS\Webhooks\Data\WebhookDestination;
use FlexCMS\Webhooks\Data\WebhookHttpResult;
use FlexCMS\Webhooks\Enums\WebhookFailureReason;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

/** @internal Performs one network delivery after the durable claim transaction commits. */
#[Internal]
final readonly class WebhookDeliveryWorker
{
    public function __construct(
        private SqlWebhookDeliveryStore $store,
        private WebhookSigner $signer,
        private WebhookUrlPolicy $urlPolicy,
        private WebhookHttpTransport $transport,
        private WebhookTopicCatalogue $topics,
        private ClockInterface $clock,
        private WebhookEgressPolicy $egress,
        private DataScopeCodec $scopeCodec,
        /** @var ?Closure(): self */
        private ?Closure $resolveWorker = null,
    ) {}

    public function workOnce(DataScope $scope, string $worker): ?WebhookDelivery
    {
        $delivery = $this->store->claim(scope: $scope, worker: $worker);

        if ($delivery === null) {
            return null;
        }

        try {
            $original = $this->scopeCodec->decode($delivery->scope);

            if (WebhookDeliveryScope::logical($scope) !== WebhookDeliveryScope::logical($original)
                || WebhookDeliveryScope::fence($scope) !== WebhookDeliveryScope::fence($original)) {
                throw new ScopeContextMismatch('Stored webhook fence differs from the claimed delivery lane.');
            }

            Container::getInstance()->make(StoredWorkRunner::class)->runStored(
                $original,
                WebhookWork::proof(scope: $original, delivery: $delivery),
                function (TenantContext $tenant) use ($original, $delivery): void {
                    $worker = $this->resolveWorker === null ? $this : ($this->resolveWorker)();
                    $worker->send($original, $delivery);
                },
            );
        } catch (InvalidArgumentException|ScopeContextMismatch|ScopeStale) {
            $this->store->quarantine(scope: $scope, delivery: $delivery);
        }

        return $this->store->find(scope: $scope, id: $delivery->id) ?? $delivery;
    }

    public function reconcile(DataScope $scope, string $deliveryId): bool
    {
        $delivery = $this->store->find(scope: $scope, id: $deliveryId);

        return $delivery !== null && Container::getInstance()->make(ProviderEffectRecovery::class)->recover(WebhookWork::effect(scope: $scope, delivery: $delivery));
    }

    private function send(DataScope $scope, WebhookDelivery $delivery): ?WebhookDelivery
    {
        $keyRefs = $this->store->signingKeyRefs(scope: $scope, delivery: $delivery);

        if ($keyRefs === null) {
            return $this->store->find(scope: $scope, id: $delivery->id) ?? $delivery;
        }

        try {
            $topic = $this->topics->get(name: $delivery->topic, version: $delivery->topicVersion);

            if ($topic->major !== $delivery->major) {
                throw new ApiError(errorCode: OperationsErrorCode::UnknownMessageContract, status: 422, message: 'Webhook topic major changed.');
            }
        } catch (ApiError) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::TopicUnavailable,
                durationMs: 0,
            ));
        }

        try {
            $destination = WebhookDestination::fromUrl($delivery->endpointSnapshot);
        } catch (InvalidArgumentException) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::UrlForbidden,
                durationMs: 0,
            ));
        }

        if (! $this->egress->allows(scope: $scope, destination: $destination)) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::EgressDenied,
                durationMs: 0,
            ));
        }

        try {
            $signed = $this->signer->sign(
                deliveryId: $delivery->id,
                timestamp: $this->clock->now()->getTimestamp(),
                rawBody: $delivery->body,
                secretRefs: $keyRefs,
            );
        } catch (Throwable) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::SigningUnavailable,
                durationMs: 0,
            ));
        }

        try {
            $request = $this->urlPolicy->validate(
                url: $delivery->endpointSnapshot,
                body: $delivery->body,
                signedHeaders: $signed,
                effectKey: $delivery->effectKey,
            );
        } catch (InvalidArgumentException) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::UrlForbidden,
                durationMs: 0,
            ));
        } catch (RuntimeException) {
            return $this->finish(scope: $scope, delivery: $delivery, result: new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::DnsUnavailable,
                durationMs: 0,
            ));
        }

        if ($delivery->claimToken === null || $delivery->leaseUntil === null) {
            return null;
        }

        $container = Container::getInstance();
        $ledger = $container->make(ProviderEffectLedger::class);
        $admission = $container->make(ScopeAdmission::class);
        $effect = WebhookWork::effect(scope: $scope, delivery: $delivery);
        $prior = $ledger->inspect($effect);

        if ($prior !== null && $prior->state !== 'reconciled'
            && ! $container->make(ProviderEffectRecovery::class)->recover($effect)) {
            return null;
        }
        $ticket = ReferenceWrites::reserveEffect(scope: $scope, attempt: new ProviderAttempt(
            effect: $effect, ownerRef: $delivery->id, claimToken: $delivery->claimToken, attempt: $delivery->attempt,
            deadline: $delivery->leaseUntil, digest: WebhookWork::deliveryDigest($delivery),
        ), producer: 'flexcms/webhooks', ledger: $ledger);

        if (! $this->store->startSending(scope: $scope, delivery: $delivery, ticket: $ticket->id)) {
            $ledger->observe($ticket, new ProviderObservation(kind: ProviderObservationKind::Absent, reference: 'owner-send-not-started', observer: WebhookWork::Owner));
            $container->make(ProviderEffectRecovery::class)->recover($effect);

            return null;
        }

        try {
            $result = $this->transport->send($request);
        } catch (Throwable) {
            $result = new WebhookHttpResult(
                status: null,
                retryAfter: null,
                errorCode: WebhookFailureReason::NetworkFailure,
                durationMs: 0,
            );
        }

        $kind = $this->store->observation($result);
        $ledger->observe($ticket, new ProviderObservation(kind: $kind, reference: $result->providerRef ?? match ($kind) {
            ProviderObservationKind::Confirmed => $delivery->effectKey,
            default => $result->errorCode->value ?? 'http-'.($result->status ?? 0),
        }, observer: WebhookWork::Owner));

        if ($this->store->finish(scope: $scope, delivery: $delivery, result: $result, sent: true)) {
            $admission->settle($ticket, new AttemptEvidence(outcome: $kind === ProviderObservationKind::Unknown ? 'unknown' : 'reconciled', reference: $delivery->id));
        }

        return null;
    }

    private function finish(
        DataScope $scope,
        WebhookDelivery $delivery,
        WebhookHttpResult $result,
    ): WebhookDelivery {
        $this->store->finish(scope: $scope, delivery: $delivery, result: $result);

        return $this->store->find(scope: $scope, id: $delivery->id) ?? $delivery;
    }
}
