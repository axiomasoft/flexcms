<?php

declare(strict_types=1);

namespace Flex\Notifications\Runtime\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Foundation\Context\ProviderDelivery;
use Flex\Notifications\Delivery\Contracts\DeliveryExecution;
use Flex\Notifications\Delivery\Contracts\NotificationChannelDriver;
use Flex\Notifications\Delivery\Contracts\RecipientResolver;
use Flex\Notifications\Delivery\Data\DeliveryClaim;
use Flex\Notifications\Delivery\Data\DeliveryInput;
use Flex\Notifications\Delivery\Data\DeliveryOutcome;
use Flex\Notifications\Delivery\Enums\DeliveryOutcomeKind;
use Flex\Notifications\Inbox\Contracts\NotificationPolicy;
use Flex\Notifications\Inbox\Data\NotificationAction;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class DeliveryCoordinator implements DeliveryExecution
{
    public function __construct(
        private DeliveryStore $deliveries,
        private ChannelDrivers $drivers,
        private RecipientResolver $recipients,
        private NotificationPolicy $policy,
        private NotificationVisibility $visibility,
        private StoredWorkRunner $work,
        private ProviderDelivery $effects,
        /** @var Closure(): self */
        private Closure $resolveWorker,
    ) {}

    public function deliver(string $deliveryId): void
    {
        $claim = $this->deliveries->claim($deliveryId);

        if ($claim === null) {
            return;
        }

        try {
            $this->work->runStored(scope: $claim->scope, proof: $claim->proof, work: function (TenantContext $tenant) use ($claim): void {
                // Enter the stored tenant first. A previous job may have owned a different connection.
                ($this->resolveWorker)()->send($claim, $tenant);
            });
        } catch (ScopeContextMismatch|ScopeStale $error) {
            $this->deliveries->quarantine($claim);

            throw $error;
        }
    }

    public function reconcile(string $deliveryId): void
    {
        $effect = $this->deliveries->effect($deliveryId);

        if ($effect !== null) {
            $this->effects->recover($effect);
        }
    }

    private function send(DeliveryClaim $claim, TenantContext $tenant): void
    {
        $context = new NotificationContext(tenant: $tenant, actorKind: $claim->scope->principalKind, actorId: $claim->scope->principalId);
        $rows = $this->deliveries->subjectRows($claim);

        if ($rows === []) {
            $this->deliveries->skip(claim: $claim, reason: 'notification-unavailable');

            return;
        }

        $recipient = null;
        foreach ($rows as $row) {
            $subject = $this->visibility->subject($row);

            if (! $this->visibility->allows(context: $context, subject: $subject) || ! $this->policy->allows(context: $context, action: NotificationAction::Notify, subject: $subject)) {
                $this->deliveries->skip(claim: $claim, reason: 'policy-denied');

                return;
            }
            $recipient = $subject->recipient;
        }

        $driver = $this->drivers->find($claim->channel);

        if ($driver === null || $driver->descriptor()->version !== $claim->driverVersion) {
            $this->deliveries->skip(claim: $claim, reason: 'provider-unconfigured');

            return;
        }
        $target = $this->recipients->resolve(context: $context, recipient: $recipient, channel: $claim->channel);

        if ($target === null || $target->channel !== $claim->channel || $target->reference === ''
            || ($claim->targetReference !== null && $target->reference !== $claim->targetReference)) {
            $this->deliveries->skip(claim: $claim, reason: 'recipient-unavailable');

            return;
        }

        $input = new DeliveryInput(
            deliveryKey: $claim->deliveryKey, attemptEpoch: $claim->epoch, target: $target, message: $claim->message, context: $context,
            messageSha256: $claim->messageHash, templateVersion: $claim->templateVersion, policyVersion: $claim->policyVersion, driverVersion: $claim->driverVersion,
        );

        if ($driver instanceof InAppChannelDriver) {
            $this->deliveries->complete(claim: $claim, outcome: $driver->send($input));

            return;
        }

        $this->sendExternal(claim: $claim, driver: $driver, input: $input);
    }

    private function sendExternal(DeliveryClaim $claim, NotificationChannelDriver $driver, DeliveryInput $input): void
    {
        $descriptor = $driver->descriptor();
        $namespace = 'notification.'.hash('sha256', json_encode([$descriptor->key, $descriptor->version, $descriptor->dedupScope], JSON_THROW_ON_ERROR));

        if (($claim->providerNamespace !== null && $claim->providerNamespace !== $namespace)
            || ! $this->deliveries->freezeTarget(claim: $claim, namespace: $namespace, target: $input->target->reference)) {
            return;
        }

        $effect = DeliveryStore::effectRef(scope: $claim->scope, namespace: $namespace, key: $claim->deliveryKey);
        $ticket = $this->effects->start(scope: $claim->scope, attempt: new ProviderAttempt(
            effect: $effect,
            ownerRef: $claim->id,
            claimToken: $claim->token,
            attempt: $claim->attempts,
            deadline: $claim->deadline,
            digest: DeliveryStore::providerDigest(messageHash: $claim->messageHash, namespace: $namespace, target: $input->target->reference),
        ), producer: 'flexcms/notifications', start: fn (string $id): bool => $this->deliveries->startSending(claim: $claim, ticketId: $id));
        if ($ticket === null) {
            return;
        }

        try {
            $outcome = $driver->send($input);
        } catch (Throwable $exception) {
            $outcome = new DeliveryOutcome(kind: DeliveryOutcomeKind::Unknown, providerRef: null, retryAfter: null, reason: 'worker-exception');
            $this->record(claim: $claim, outcome: $outcome, ticket: $ticket);

            throw $exception;
        }

        $this->record(claim: $claim, outcome: $outcome, ticket: $ticket);
    }

    private function record(DeliveryClaim $claim, DeliveryOutcome $outcome, AdmissionTicket $ticket): void
    {
        if ($outcome->kind === DeliveryOutcomeKind::Completed && $outcome->providerRef === null) {
            $outcome = new DeliveryOutcome(kind: $outcome->kind, providerRef: $claim->deliveryKey, retryAfter: null, reason: $outcome->reason);
        }

        if ($outcome->kind === DeliveryOutcomeKind::Retryable && ! $outcome->absenceProven) {
            $outcome = new DeliveryOutcome(kind: DeliveryOutcomeKind::Unknown, providerRef: null, retryAfter: null, reason: 'unproven-resend');
        }
        $this->effects->finish(
            $ticket, self::observation(outcome: $outcome, effectKey: $claim->deliveryKey), $claim->id,
            fn (): bool => $this->deliveries->complete(claim: $claim, outcome: $outcome, state: DeliveryState::Sending),
        );
    }

    public static function observation(DeliveryOutcome $outcome, string $effectKey): ProviderObservation
    {
        $kind = match ($outcome->kind) {
            DeliveryOutcomeKind::Accepted => ProviderObservationKind::Accepted,
            DeliveryOutcomeKind::Completed => ProviderObservationKind::Confirmed,
            DeliveryOutcomeKind::Retryable => $outcome->absenceProven ? ProviderObservationKind::Absent : ProviderObservationKind::Unknown,
            DeliveryOutcomeKind::Permanent => ProviderObservationKind::Permanent,
            DeliveryOutcomeKind::Unknown => ProviderObservationKind::Unknown,
        };

        return new ProviderObservation(kind: $kind, reference: $outcome->providerRef ?? match ($kind) {
            ProviderObservationKind::Confirmed => $effectKey,
            ProviderObservationKind::Absent => 'retry-after-'.($outcome->retryAfter ?? 60),
            default => $outcome->reason,
        }, observer: DeliveryIntents::Owner);
    }
}
