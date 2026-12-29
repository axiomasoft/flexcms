<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Telemetry\Signals;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/**
 * REC-DLQ-REDRIVE: replay named dead attempts. Same identity. No leased/suppressed bypass.
 */
#[Internal]
final readonly class DlqRedrive
{
    public function __construct(
        private DeliveryGate $gate,
        private AuditIntents $audits,
        private Signals $signals,
        private SpaceTransactions $transactions,
        private AuditIds $auditIds,
    ) {}

    /**
     * @param  list<string>  $identities  event_id|destination_revision
     * @return array{schema: string, count: int, rows: list<array{identity: string, status: string|null, eligible: bool}>, outcome: string}
     */
    public function dryRun(array $identities, ActorRef $actor, ?SpaceId $space = null): array
    {
        $targetSpace = $space ?? SpaceId::from('default');
        $rows = [];

        foreach ($this->normalize($identities) as $identity) {
            $delivery = $this->find($identity, $targetSpace);
            $rows[] = [
                'identity' => $identity,
                'status' => $delivery?->status,
                'eligible' => $delivery instanceof WebhookDelivery && $delivery->status === WebhookDeliveryStatus::Dead->value,
            ];
        }

        $manifest = [
            'schema' => 'chatom-redrive-manifest/v1',
            'count' => count($rows),
            'rows' => $rows,
            'outcome' => RepairOutcome::DryRun->value,
        ];
        $this->audit($actor, $this->normalize($identities), RepairOutcome::DryRun, space: $targetSpace);

        return $manifest;
    }

    /**
     * @param  list<string>  $identities
     * @return array{schema: string, count: int, rows: list<array{identity: string, outcome: string, reason?: string}>}
     */
    public function apply(array $identities, ActorRef $actor, ?SpaceId $space = null): array
    {
        $targetSpace = $space ?? SpaceId::from('default');
        $results = [];

        foreach ($this->normalize($identities) as $identity) {
            $results[] = $this->applyOne($identity, $actor, $targetSpace);
        }

        return [
            'schema' => 'chatom-redrive-manifest/v1',
            'count' => count($results),
            'rows' => $results,
        ];
    }

    /**
     * @return array{identity: string, outcome: string, reason?: string}
     */
    private function applyOne(string $identity, ActorRef $actor, SpaceId $space): array
    {
        $auditId = $this->auditIds->generate();
        $occurredAt = new DateTimeImmutable;

        return $this->transactions->run($space,
            fn (): array => $this->applyLocal($identity, $actor, $auditId, $occurredAt, $space));
    }

    /** @return array{identity: string, outcome: string, reason?: string} */
    private function applyLocal(string $identity, ActorRef $actor, AuditId $auditId, DateTimeImmutable $occurredAt, SpaceId $space): array
    {
        $delivery = $this->find($identity, $space);

        if (! $delivery instanceof WebhookDelivery) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'not_found', $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'not_found'];
        }

        if ($delivery->status === WebhookDeliveryStatus::Leased->value) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, WebhookDeliveryStatus::Leased->value, $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => WebhookDeliveryStatus::Leased->value];
        }

        if ($delivery->status === WebhookDeliveryStatus::Suppressed->value) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, WebhookDeliveryStatus::Suppressed->value, $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => WebhookDeliveryStatus::Suppressed->value];
        }

        if ($delivery->status !== WebhookDeliveryStatus::Dead->value) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'not_dead', $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'not_dead'];
        }

        $endpoint = WebhookStorage::endpoint(resolve(SpaceDefinitions::class)->get($space))
            ->newQuery()
            ->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'endpoint_missing', $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'endpoint_missing'];
        }

        $denial = $this->gate->denial(delivery: $delivery, endpoint: $endpoint);

        if (is_string($denial)) {
            $updated = $this->casDead($delivery, [
                'status' => WebhookDeliveryStatus::Suppressed->value,
                'failure_class' => $denial,
                'next_retry_at' => null,
                'lease_token' => null,
                'lease_expires_at' => null,
            ]);
            $outcome = $updated ? RepairOutcome::Suppressed : RepairOutcome::Refused;
            $this->audit($actor, [$identity], $outcome, $denial, $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => $outcome->value, 'reason' => $denial];
        }

        $updated = $this->casDead($delivery, [
            'status' => WebhookDeliveryStatus::Pending->value,
            'attempts' => 0,
            'next_retry_at' => now(),
            'last_error' => null,
            'failure_class' => null,
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);

        if (! $updated) {
            $this->audit($actor, [$identity], RepairOutcome::Refused, 'cas_lost', $auditId, $occurredAt, $space);

            return ['identity' => $identity, 'outcome' => RepairOutcome::Refused->value, 'reason' => 'cas_lost'];
        }

        $this->audit($actor, [$identity], RepairOutcome::Applied, null, $auditId, $occurredAt, $space);

        return ['identity' => $identity, 'outcome' => RepairOutcome::Applied->value];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function casDead(WebhookDelivery $delivery, array $values): bool
    {
        $values['updated_at'] = now();

        return $delivery->getConnection()->table($delivery->getTable())
            ->where($delivery->getKeyName(), $delivery->getKey())
            ->where('status', WebhookDeliveryStatus::Dead->value)
            ->update($values) === 1;
    }

    private function find(string $identity, SpaceId $space): ?WebhookDelivery
    {
        [$eventId, $revision] = array_pad(explode('|', $identity, 2), 2, '');

        if ($eventId === '' || $revision === '') {
            return null;
        }

        return WebhookStorage::delivery(resolve(SpaceDefinitions::class)->get($space))
            ->newQuery()
            ->where('event_id', $eventId)
            ->where('destination_revision', $revision)
            ->first();
    }

    /**
     * @param  list<string>  $identities
     * @return list<string>
     */
    private function normalize(array $identities): array
    {
        return array_values(array_unique(array_filter(
            $identities,
            static fn (string $id): bool => $id !== '',
        )));
    }

    /**
     * @param  list<string>  $identities
     */
    private function audit(
        ActorRef $actor,
        array $identities,
        RepairOutcome $outcome,
        ?string $reason = null,
        ?AuditId $auditId = null,
        ?DateTimeImmutable $occurredAt = null,
        ?SpaceId $space = null,
    ): void {
        $identity = $identities[0] ?? '';
        [$eventId, $revision] = array_pad(explode('|', $identity, 2), 2, '');
        $auditId ??= $this->auditIds->generate();
        $correlation = $auditId->value;
        $intent = new AuditIntent(
            id: $auditId,
            space: $space ?? SpaceId::from('default'),
            action: AuditAction::Redrive,
            actor: $actor,
            target: [
                'event_id' => $eventId,
                'destination_revision' => $revision,
                'reason_code' => $reason ?? $outcome->value,
                'count' => (string) count($identities),
            ],
            outcome: $outcome->value,
            occurredAt: $occurredAt ?? new DateTimeImmutable,
            correlationId: $correlation,
        );

        if ($this->transactions->connection($intent->space)->transactionLevel() > 0) {
            $this->audits->record($intent);
        } else {
            $this->transactions->run($intent->space, fn (): AuditId => $this->audits->record($intent));
        }
        $this->signals->corr($correlation, 'redrive.'.$outcome->value);
    }
}
