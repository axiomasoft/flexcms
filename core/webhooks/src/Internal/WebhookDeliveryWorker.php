<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Foundation\Context\ProviderDelivery;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Webhooks\Contracts\WebhookEgressPolicy;
use Flex\Webhooks\Contracts\WebhookHttpTransport;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\WebhookDelivery;
use Flex\Webhooks\Data\WebhookDestination;
use Flex\Webhooks\Data\WebhookHttpResult;
use Flex\Webhooks\Enums\WebhookFailureReason;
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
        private StoredWorkRunner $work,
        private ProviderDelivery $effects,
        /** @var Closure(): self */
        private Closure $resolveWorker,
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

            $this->work->runStored(
                $original,
                WebhookWork::proof(scope: $original, delivery: $delivery),
                function (TenantContext $tenant) use ($original, $delivery): void {
                    ($this->resolveWorker)()->send($original, $delivery);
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

        return $delivery !== null && $this->effects->recover(WebhookWork::effect(scope: $scope, delivery: $delivery));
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

        $ticket = $this->effects->start(scope: $scope, attempt: new ProviderAttempt(
            effect: WebhookWork::effect(scope: $scope, delivery: $delivery),
            ownerRef: $delivery->id, claimToken: $delivery->claimToken, attempt: $delivery->attempt,
            deadline: $delivery->leaseUntil, digest: WebhookWork::deliveryDigest($delivery),
        ), producer: 'flexcms/webhooks', start: fn (string $id): bool => $this->store->startSending(scope: $scope, delivery: $delivery, ticket: $id));
        if ($ticket === null) {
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
        $observation = new ProviderObservation(kind: $kind, reference: $result->providerRef ?? match ($kind) {
            ProviderObservationKind::Confirmed => $delivery->effectKey,
            default => $result->errorCode->value ?? 'http-'.($result->status ?? 0),
        }, observer: WebhookWork::Owner);
        $this->effects->finish(
            $ticket, $observation, $delivery->id,
            fn (): bool => $this->store->finish(scope: $scope, delivery: $delivery, result: $result, sent: true),
        );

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
