<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Enums\AuditAppendResult;
use Chatom\Audit\Exceptions\AuditContentConflict;
use Chatom\Outbox\Internal\DeliveryJson;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionWork;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Internal\Services\Redactor;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Durable A24 trail on the application connection. Target keys are allow-listed;
 * bodies, secrets, and viewer projections never persist.
 */
#[Internal]
final readonly class DatabaseAuditRecorder implements IdempotentAuditSink
{
    /**
     * @var list<string>
     */
    private const array TARGET_KEYS = [
        'channel_id',
        'message_id',
        'member_id',
        'endpoint_id',
        'topic_id',
        'post_id',
        'flag_id',
        'status',
        'reopened',
        'role',
        'previous_role',
        'action',
        'reason_code',
        'projection',
        'space',
        'range_digest',
        'checkpoint',
        'event_id',
        'destination_revision',
        'count',
        'from',
        'to',
        'version',
    ];

    public function __construct(
        private ?ConnectionInterface $connection = null,
        private string $table = 'chatom_audit_records',
        private ?SpaceTransactions $transactions = null,
    ) {}

    public function usesConnection(ConnectionInterface $connection): bool
    {
        return $this->resolvedConnection() === $connection;
    }

    public function append(AuditRecord $record, string $contentHash): AuditAppendResult
    {
        if ($record->id === null || ! hash_equals(AuditContent::hash($record), $contentHash)
            || DeliveryJson::encode($record->target) !== DeliveryJson::encode(self::target($record->target))) {
            throw new InvalidArgumentException('AUDIT_CANONICAL_RECORD_REQUIRED');
        }

        $connection = $this->resolvedConnection();

        return ConnectionWork::run($connection, function () use ($connection, $record, $contentHash): AuditAppendResult {
            // ON CONFLICT DO NOTHING is essential on PostgreSQL: catching a duplicate INSERT would
            // leave the caller's transaction aborted. Never classify an arbitrary SQL exception as a replay.
            $inserted = $connection->table($this->table)->insertOrIgnore([
                'id' => $record->id, 'action' => $record->action->value,
                'actor_type' => $record->actor->type, 'actor_id' => $record->actor->id,
                'target' => json_encode($record->target, JSON_THROW_ON_ERROR), 'outcome' => $record->outcome,
                'correlation_id' => $record->correlationId, 'occurred_at' => $record->occurredAt->format('Y-m-d H:i:s'),
            ]);

            if ($inserted === 1) {
                return AuditAppendResult::Appended;
            }
            $row = $connection->table($this->table)->where('id', $record->id)->lockForUpdate()->first();

            if ($row === null) {
                throw new AuditContentConflict;
            }
            $stored = AuditContent::decode([
                'id' => $row->id, 'action' => $row->action, 'actor_type' => $row->actor_type, 'actor_id' => $row->actor_id,
                'target' => is_string($row->target) ? json_decode($row->target, true, flags: JSON_THROW_ON_ERROR) : (array) $row->target,
                'outcome' => $row->outcome, 'correlation_id' => $row->correlation_id,
                'occurred_at' => new DateTimeImmutable(Values::string($row->occurred_at), new DateTimeZone('UTC'))->format('c'),
            ]);

            if (! hash_equals(AuditContent::hash($stored), $contentHash)) {
                throw new AuditContentConflict;
            }

            return AuditAppendResult::AlreadyPresent;
        });
    }

    /** @return list<AuditRecord> */
    public function recorded(): array
    {
        return array_values($this->resolvedConnection()->table($this->table)
            ->oldest('occurred_at')
            ->get()
            ->map(fn (object $row): AuditRecord => new AuditRecord(
                action: AuditAction::from(Values::string($row->action)),
                actor: ActorRef::of(Values::string($row->actor_type), Values::string($row->actor_id)),
                target: self::target(Values::record(is_string($row->target)
                    ? json_decode($row->target, true, 512, JSON_THROW_ON_ERROR)
                    : (array) $row->target)),
                outcome: Values::string($row->outcome),
                occurredAt: new DateTimeImmutable(Values::string($row->occurred_at), new DateTimeZone('UTC')),
                correlationId: $row->correlation_id !== null ? Values::string($row->correlation_id) : null,
                id: Values::string($row->id),
            ))
            ->all());
    }

    private function resolvedConnection(): ConnectionInterface
    {
        return $this->transactions?->connection(SpaceId::from('default'))
            ?? $this->connection
            ?? throw new LogicException('DATABASE_AUDIT_CONNECTION_REQUIRED');
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, string|bool|null>
     */
    public static function target(array $target): array
    {
        $clean = [];

        foreach ($target as $key => $value) {
            if (! in_array($key, self::TARGET_KEYS, true)) {
                continue;
            }

            if ($key === 'reopened' && is_bool($value)) {
                $clean[$key] = $value;

                continue;
            }

            if ($value === null && in_array($key, ['from', 'to'], true)) {
                $clean[$key] = null;

                continue;
            }

            if (! is_scalar($value) || is_bool($value) || $value === '') {
                continue;
            }

            $rendered = (string) $value;

            // A reason code is an identifier; free-form moderation text stays in the owner store.
            if ($key === 'reason_code' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}\z/', $rendered) !== 1) {
                continue;
            }

            // Rotation records a decimal key version. Any other value under this
            // key is dropped so a secret cannot ride along under that name.
            if ($key === 'version' && preg_match('/\A[0-9]+\z/', $rendered) !== 1) {
                continue;
            }

            $clean[$key] = $rendered;
        }

        /** @var array<string, mixed> $redacted */
        $redacted = Redactor::fields($clean);

        $out = [];

        foreach ($redacted as $key => $value) {
            if ((is_string($value) && $value !== '[redacted]') || ($key === 'reopened' && is_bool($value)) || ($value === null && in_array($key, ['from', 'to'], true))) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
