<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Events\EventFamilyRegistry;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Enums\Internal\WebhookDeliveryStatus;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use RuntimeException;

#[Internal]
final readonly class WebhookFanout implements OutboxConsumer
{
    public function __construct(
        private SpaceTransactions $transactions,
        private ?EventFamilyRegistry $families = null,
    ) {}

    public function key(): string
    {
        return 'webhooks';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! (($this->families ?? resolve(EventFamilyRegistry::class))->findWire($record->event)?->shared() ?? false)) {
            return false;
        }
        $eligible = $this->eligibleEndpoints(space: $space, event: $record->event);
        if ($eligible === []) {
            return false;
        }

        $deliveryIds = $this->insertDeliveries(space: $space, record: $record, eligible: $eligible);

        $spaceId = $space->spaceId();
        $this->transactions->afterCommit($spaceId, static function () use ($deliveryIds, $spaceId): void {
            foreach ($deliveryIds as $deliveryId) {
                Bus::dispatch(new DeliverWebhook(deliveryId: $deliveryId, space: $spaceId));
            }
        });

        return true;
    }

    /**
     * @return list<array{id: string, revision: int}>
     */
    private function eligibleEndpoints(Space $space, string $event): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $rows = $connection->table($space->table('webhook_endpoints'))
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->get(['id', 'events', 'space', 'storage_connection', 'delivery_scope', 'scope_allowlist', 'allow_cross_scope', 'revision']);

        $eligible = [];

        foreach ($rows as $row) {
            $events = json_decode(StoredValue::string($row->events), true);
            $subscribed = is_array($events) && in_array($event, $events, true);
            $sameSpace = ! isset($row->space) || StoredValue::string($row->space) === '' || StoredValue::string($row->space) === $space->getId();
            $storage = isset($row->storage_connection) ? StoredValue::string($row->storage_connection) : '';
            $sameStorage = $storage === '' || $storage === $space->connectionName();
            $scope = isset($row->delivery_scope) ? StoredValue::string($row->delivery_scope) : 'storage';

            if (! $subscribed) {
                continue;
            }

            if ($scope === 'trusted_global' && $this->trustedForSpace(row: $row, spaceId: $space->getId())) {
                $eligible[] = ['id' => StoredValue::string($row->id), 'revision' => StoredValue::integer($row->revision ?? 1)];

                continue;
            }

            if ($scope !== 'trusted_global' && $sameSpace && $sameStorage && ! (bool) ($row->allow_cross_scope ?? false)) {
                $eligible[] = ['id' => StoredValue::string($row->id), 'revision' => StoredValue::integer($row->revision ?? 1)];
            }
        }

        return $eligible;
    }

    private function trustedForSpace(object $row, string $spaceId): bool
    {
        $raw = $row->scope_allowlist ?? null;
        $list = is_string($raw) ? json_decode($raw, true) : $raw;

        if (! is_array($list) || $list === []) {
            return false;
        }

        foreach ($list as $id) {
            if (! is_string($id) || $id === '' || str_contains($id, '*')) {
                return false;
            }
        }

        return in_array($spaceId, $list, true);
    }

    /**
     * @param  list<array{id: string, revision: int}>  $eligible
     * @return list<string>
     */
    private function insertDeliveries(Space $space, OutboxRecord $record, array $eligible): array
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = $space->table('webhook_deliveries');
        $strategy = IdStrategy::from($space->idStrategyKey());
        $encodedPayload = json_encode($record->payload, JSON_THROW_ON_ERROR);
        $now = now();

        $rows = [];
        $destinations = [];
        $generatedIds = [];

        foreach ($eligible as $endpoint) {
            $destination = $endpoint['id'].':'.$endpoint['revision'];
            $destinations[] = $destination;

            $row = [
                'endpoint_id' => $endpoint['id'],
                'event_id' => $record->eventId,
                'destination_revision' => $destination,
                'event' => $record->event,
                'payload' => $encodedPayload,
                'status' => WebhookDeliveryStatus::Pending->value,
                'attempts' => 0,
                'next_retry_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($strategy === IdStrategy::Uuid7) {
                $id = (string) Str::uuid7();
                $row = ['id' => $id, ...$row];
                $generatedIds[$destination] = $id;
            } elseif ($strategy === IdStrategy::Ulid) {
                $id = (string) Str::ulid();
                $row = ['id' => $id, ...$row];
                $generatedIds[$destination] = $id;
            }

            $rows[] = $row;
        }

        // Laravel's insertOrIgnore uses ON CONFLICT DO NOTHING on PostgreSQL, so idempotent
        // (event_id, destination_revision) collisions do not poison the enclosing transaction.
        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $inserted += $connection->table($table)->insertOrIgnore($chunk);
        }

        if ($strategy !== IdStrategy::Bigint && $inserted === count($rows)) {
            return array_values($generatedIds);
        }

        $found = [];
        foreach (array_chunk($destinations, 500) as $chunk) {
            $existing = $connection->table($table)
                ->where('event_id', $record->eventId)
                ->whereIn('destination_revision', $chunk)
                ->get(['id', 'destination_revision']);

            foreach ($existing as $existingRow) {
                $found[StoredValue::string($existingRow->destination_revision)] = StoredValue::string($existingRow->id);
            }
        }

        // Only (event_id, destination_revision) collisions are idempotent replays. Any missing
        // row means an unrelated key collision or integrity failure prevented insertion.
        if (count($found) !== count($destinations)) {
            throw new RuntimeException('WEBHOOK_DELIVERY_INSERT_FAILED');
        }

        $deliveryIds = [];
        foreach ($destinations as $destination) {
            if (! isset($found[$destination])) {
                throw new RuntimeException('WEBHOOK_DELIVERY_INSERT_FAILED');
            }
            $deliveryIds[] = $found[$destination];
        }

        return $deliveryIds;
    }
}
