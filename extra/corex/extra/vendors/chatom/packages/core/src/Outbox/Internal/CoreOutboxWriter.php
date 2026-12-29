<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Internal\IntegrationEventFanout;
use Chatom\Outbox\Contracts\RestrictedOutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Data\OutboxStageResult;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use RuntimeException;

/** Stages and consumes events atomically on the space connection. */
#[Internal]
final readonly class CoreOutboxWriter implements OutboxWriter
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $plugins,
        private EventFamilyRegistry $families,
    ) {}

    public function dispatch(OutboxEvent $event, array $payload, ?string $space = null): void
    {
        $eventId = is_string($payload['event_id'] ?? null) && $payload['event_id'] !== ''
            ? $payload['event_id'] : (string) Str::uuid7();
        $topic = isset($payload['channel_id']) ? Values::string($payload['channel_id']) : null;
        $this->stage($this->spaces->get(SpaceId::from($space ?? 'default')), $event->value, $eventId, $payload, $topic);
    }

    public function pendingAgeSeconds(SpaceId $space): float
    {
        $connection = $this->transactions->connection($space);
        $table = DeliveryStorage::table($this->spaces, $space, 'outbox');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return 0.0;
        }
        $now = DeliveryClock::read($connection);
        $oldest = $connection->table($table)->where('space', $space->value)
            ->whereIn('status', OutboxRowStatus::values(OutboxRowStatus::Open, OutboxRowStatus::Pending))
            ->where('available_at', '<=', $now->format('Y-m-d H:i:s'))->min('available_at');

        return is_string($oldest) && $oldest !== ''
            ? (float) max(0, $now->getTimestamp() - new DateTimeImmutable($oldest, new DateTimeZone('UTC'))->getTimestamp())
            : 0.0;
    }

    public function stage(Space $space, string $event, string $eventId, array $payload, ?string $topic = null): OutboxStageResult
    {
        $connection = $this->transactions->connection($space->spaceId());
        $run = fn (): OutboxStageResult => $this->expand($space, $event, $eventId, $payload, $topic);

        return $connection->transactionLevel() === 0 ? $this->transactions->run($space->spaceId(), $run) : $run();
    }

    /**
     * Called by the core outbox relay on a row it holds locked.
     *
     * @param  array<string, mixed>  $row
     */
    public function completeLocked(Space $space, array $row): OutboxStageResult
    {
        $eventId = Values::string($row['event_id']);
        $status = isset($row['status']) ? Values::string($row['status']) : '';

        if ($status !== '' && ! in_array($status, OutboxRowStatus::values(OutboxRowStatus::Open, OutboxRowStatus::Pending), true)) {
            return new OutboxStageResult($eventId, $status, true, []);
        }

        $stored = $row['payload'] ?? [];
        $payload = is_string($stored) ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : $stored;
        $record = new OutboxRecord(
            eventId: $eventId,
            event: Values::string($row['event']),
            payload: is_array($payload) ? Values::record($payload) : [],
            topic: isset($row['topic']) ? Values::string($row['topic']) : null,
        );

        return $this->fanOutAndFinalize($space, $record);
    }

    /** @param array<string, mixed> $payload */
    private function expand(Space $space, string $event, string $eventId, array $payload, ?string $topic): OutboxStageResult
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($this->spaces, $space->spaceId(), 'outbox');
        $now = DeliveryClock::now($connection);
        // Laravel's insertOrIgnore uses ON CONFLICT DO NOTHING on PostgreSQL;
        // a duplicate does not poison the enclosing domain transaction.
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $inserted = $connection->table($table)->insertOrIgnore([
            ...$this->key($space),
            'event_id' => $eventId,
            'space' => $space->getId(),
            'topic' => $topic,
            'event' => $event,
            'payload' => $encoded,
            'available_at' => $now,
            'status' => OutboxRowStatus::Open->value,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // A row this transaction just inserted is already locked by it and holds exactly these values, so consumers
        // get the payload as stored (decoded JSON) without a read-back. Only an existing event (a replay or a relay
        // retry) is read under lock for its stored state.
        $record = $inserted === 1
            ? $this->record(eventId: $eventId, event: $event, payload: $encoded, topic: $topic)
            : $this->lockExisting(owner: $space, eventId: $eventId,
                space: $space->getId(), event: $event, payload: $encoded, topic: $topic);

        if (! $record instanceof OutboxRecord) {
            return new OutboxStageResult($eventId, $record, true, []);
        }

        return $this->fanOutAndFinalize($space, $record);
    }

    private function fanOutAndFinalize(Space $space, OutboxRecord $record): OutboxStageResult
    {
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($this->spaces, $space->spaceId(), 'outbox');
        $now = DeliveryClock::now($connection);

        $worked = [];
        $isRestrictedIntegration = isset($record->payload['__integration'])
            && ! ($this->families->findWire($record->event)?->shared() ?? false);

        foreach ($this->plugins->outboxConsumers() as $consumer) {
            // Restricted new facts require an exact registered subscription and its recipient policy.
            // Historical enum events retain their existing consumer path.
            if ($isRestrictedIntegration
                && ! $consumer instanceof IntegrationEventFanout
                && (! $consumer instanceof RestrictedOutboxConsumer || ! in_array($record->event, $consumer->families(), true))) {
                continue;
            }

            if ($consumer->consume($space, $record)) {
                $worked[] = $consumer->key();
            }
        }
        $status = ($worked === [] ? OutboxRowStatus::Settled : OutboxRowStatus::Fanned)->value;
        $connection->table($table)->where('event_id', $record->eventId)->update([
            'status' => $status, 'dispatched_at' => $now, 'updated_at' => $now,
        ]);

        return new OutboxStageResult($record->eventId, $status, false, $worked);
    }

    /**
     * The row key in the id strategy of the space: a bigint outbox keys by auto-increment, a string key is generated.
     * The identity of an event is `event_id`, never the row key.
     *
     * @return array{id?: string}
     */
    private function key(Space $space): array
    {
        return match (IdStrategy::from($space->idStrategyKey())) {
            IdStrategy::Bigint => [],
            IdStrategy::Ulid => ['id' => (string) Str::ulid()],
            IdStrategy::Uuid7 => ['id' => (string) Str::uuid7()],
        };
    }

    /** The stored record of an event still to expand, or the terminal status it already reached. */
    private function lockExisting(Space $owner, string $eventId, string $space, string $event, string $payload, ?string $topic): OutboxRecord|string
    {
        $row = $this->transactions->connection($owner->spaceId())
            ->table(DeliveryStorage::owner($this->spaces, $owner->spaceId())->table('outbox'))
            ->where('event_id', $eventId)->lockForUpdate()->first();

        if ($row === null) {
            throw new RuntimeException('Outbox intent was not recorded.');
        }

        if ($row->space !== $space || $row->event !== $event || $row->topic !== $topic
            || CanonicalJson::of(Values::record(json_decode(Values::string($row->payload), true, flags: JSON_THROW_ON_ERROR)))
                !== CanonicalJson::of(Values::record(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('OUTBOX_INTENT_CONFLICT');
        }

        if (! in_array(Values::string($row->status), OutboxRowStatus::values(OutboxRowStatus::Open, OutboxRowStatus::Pending), true)) {
            return Values::string($row->status);
        }

        return $this->record(
            eventId: $eventId,
            event: Values::string($row->event),
            payload: Values::string($row->payload),
            topic: $row->topic === null ? null : Values::string($row->topic),
        );
    }

    private function record(string $eventId, string $event, string $payload, ?string $topic): OutboxRecord
    {
        $stored = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        return new OutboxRecord($eventId, $event, is_array($stored) ? Values::record($stored) : [], $topic);
    }
}
