<?php

declare(strict_types=1);

namespace Flex\Outbox\Classic;

use Closure;
use DateTimeZone;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Consumer\EqualJitterBackoff;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Outbox\Schema\OutboxSchemaConfig;
use Flex\Outbox\Writer\OutboxEnvelopeMismatchException;
use Flex\Outbox\Writer\OutboxTransactionRequiredException;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Hardened classic-mode transactional outbox driver backed by `sys_outbox_events`
 * and consumer deduplication table `sys_outbox_receipts`.
 *
 * Guarantees:
 * - Writes strictly require an active transaction (transactionLevel() >= 1).
 * - Head-of-stream ordering per `ordering_key` with `FOR UPDATE SKIP LOCKED`.
 * - Bounded leases with expired-lease reaper and fenced ack/fail transitions.
 * - Consumer deduplication via `(consumer, event_id)` in `sys_outbox_receipts`.
 * - `afterCommit` callback is strictly a best-effort wakeup hint.
 */
final readonly class ClassicOutboxDriver implements EventPublisherInterface
{
    public const int MAX_ATTEMPTS = 12;

    public const int DEFAULT_LEASE_SECONDS = 30;

    public const int DEFAULT_RETENTION_SECONDS = 604_800;

    private string $eventsTable;

    private string $receiptsTable;

    private JcsCanonicalizer $jcs;

    /**
     * @param  (Closure(string, int): void)|null  $onWakeupHint
     */
    public function __construct(
        ?string $schema = null,
        private int $maxAttempts = self::MAX_ATTEMPTS,
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
        private ?Closure $onWakeupHint = null,
    ) {
        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('ClassicOutboxDriver maxAttempts must be >= 1.');
        }

        $prefix = '';
        if ($schema !== null) {
            OutboxSchemaConfig::assertIdentifier($schema, 'schema');
            $prefix = OutboxSchemaConfig::quoteIdentifier($schema).'.';
        }

        $this->eventsTable = $prefix.ClassicOutboxSchema::EVENTS_TABLE;
        $this->receiptsTable = $prefix.ClassicOutboxSchema::RECEIPTS_TABLE;
        $this->jcs = $jcs ?? new JcsCanonicalizer;
    }

    /**
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
    {
        if ($db->transactionLevel() <= 0) {
            throw new OutboxTransactionRequiredException(
                'ClassicOutboxDriver::publish() must execute inside an active database transaction.'
            );
        }

        $raw = json_encode(
            $envelope->payload === [] ? (object) [] : $envelope->payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);
        $digest = JcsDigest::ofCanonical($canonical)->value;
        if (! hash_equals($digest, $envelope->payloadSha256)) {
            throw new OutboxEnvelopeMismatchException(sprintf(
                'EventEnvelope payload_sha256 mismatch for event "%s": expected "%s", got "%s".',
                $envelope->eventId,
                $digest,
                $envelope->payloadSha256,
            ));
        }

        $occurredAtUtc = $envelope->occurredAt->setTimezone(new DateTimeZone('UTC'));
        $occurredAtMs = ((int) $occurredAtUtc->format('U')) * 1000 + intdiv((int) $occurredAtUtc->format('u'), 1000);

        $row = $db->selectOne(
            <<<SQL
                INSERT INTO {$this->eventsTable} (
                    event_id, installation_id, scope_type, scope_id, ordering_key, event_type,
                    payload, status, attempts, available_at, created_at
                ) VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), ?, ?, ?, ?,
                    CAST(? AS jsonb), 'pending', 0, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp()
                )
                RETURNING created_at
                SQL,
            [
                $envelope->eventId,
                $envelope->accountId,
                $envelope->originScopeType,
                $envelope->originScopeId,
                $envelope->orderingKey,
                $envelope->eventType,
                $canonical,
            ],
            false,
        );

        $createdAtRaw = match (true) {
            is_array($row) => $row['created_at'] ?? null,
            $row instanceof stdClass => $row->created_at ?? null,
            default => null,
        };
        if (! is_string($createdAtRaw) || $createdAtRaw === '') {
            throw new LogicException(sprintf('Classic outbox INSERT did not return created_at for event "%s".', $envelope->eventId));
        }

        $signaled = false;
        if ($this->onWakeupHint !== null && method_exists($db, 'afterCommit')) {
            try {
                $hint = $this->onWakeupHint;
                $eventId = $envelope->eventId;
                $db->afterCommit(static function () use ($db, $hint, $eventId, $occurredAtMs): void {
                    if (TransactionState::isOpen($db)) {
                        return;
                    }
                    try {
                        $hint($eventId, $occurredAtMs);
                    } catch (Throwable) {
                        // Wakeup hint is strictly best-effort; conditional DB claim is authoritative.
                    }
                });
                $signaled = true;
            } catch (RuntimeException) {
                $signaled = false;
            }
        }

        return new OutboxPublishReceipt(
            eventId: $envelope->eventId,
            createdAtRaw: $createdAtRaw,
            occurredAtMs: $occurredAtMs,
            signaled: $signaled,
            consumers: array_values(array_unique($consumers)),
        );
    }

    /**
     * Claims head-of-stream pending events per `ordering_key` using `FOR UPDATE SKIP LOCKED`.
     *
     * @return list<ClassicOutboxEvent>
     */
    public function claimNext(
        ConnectionInterface $db,
        string $leaseOwner,
        int $limit = 50,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): array {
        if ($leaseOwner === '' || $limit < 1 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('leaseOwner, positive limit, and positive leaseSeconds are required.');
        }

        $work = function (ConnectionInterface $tx) use ($leaseOwner, $limit, $leaseSeconds): array {
            $rows = $tx->select(
                <<<SQL
                    WITH candidates AS (
                        SELECT e.event_id
                          FROM {$this->eventsTable} e
                         WHERE e.status = 'pending'
                           AND e.available_at <= pg_catalog.clock_timestamp()
                           AND e.attempts < CAST(? AS integer)
                           AND NOT EXISTS (
                               SELECT 1
                                 FROM {$this->eventsTable} earlier
                                WHERE earlier.ordering_key = e.ordering_key
                                  AND earlier.event_id <> e.event_id
                                  AND (
                                      earlier.status = 'processing'
                                      OR (earlier.status = 'pending' AND earlier.seq < e.seq)
                                  )
                           )
                         ORDER BY e.seq ASC
                         LIMIT CAST(? AS integer)
                           FOR UPDATE OF e SKIP LOCKED
                    )
                    UPDATE {$this->eventsTable} target
                       SET status = 'processing',
                           attempts = target.attempts + 1,
                           lease_owner = ?,
                           lease_expires_at = pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => CAST(? AS integer))
                      FROM candidates c
                     WHERE target.event_id = c.event_id
                    RETURNING target.event_id, target.seq, target.installation_id, target.scope_type,
                              target.scope_id, target.ordering_key, target.event_type, target.payload,
                              target.status, target.attempts, target.lease_owner, target.lease_expires_at,
                              target.available_at, target.last_error, target.created_at
                    SQL,
                [$this->maxAttempts, $limit, $leaseOwner, $leaseSeconds],
                false,
            );

            return array_map(self::hydrateEvent(...), $rows);
        };

        /** @var list<ClassicOutboxEvent> $events */
        $events = $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): array => $work($tx))
            : $work($db);

        return $events;
    }

    /**
     * Reaps expired `processing` leases back to `pending` (or `failed` when max attempts reached).
     */
    public function reapExpiredLeases(ConnectionInterface $db, int $limit = 100): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('ClassicOutboxDriver reap limit must be >= 1.');
        }

        $work = function (ConnectionInterface $tx) use ($limit): int {
            return $tx->update(
                <<<SQL
                    WITH expired AS (
                        SELECT e.event_id
                          FROM {$this->eventsTable} e
                         WHERE e.status = 'processing'
                           AND e.lease_expires_at <= pg_catalog.clock_timestamp()
                         ORDER BY e.lease_expires_at ASC
                         LIMIT CAST(? AS integer)
                           FOR UPDATE OF e SKIP LOCKED
                    )
                    UPDATE {$this->eventsTable} target
                       SET status = CASE WHEN target.attempts >= CAST(? AS integer) THEN 'failed' ELSE 'pending' END,
                           lease_owner = NULL,
                           lease_expires_at = NULL,
                           available_at = pg_catalog.clock_timestamp(),
                           last_error = COALESCE(target.last_error, 'lease_expired')
                      FROM expired ex
                     WHERE target.event_id = ex.event_id
                    SQL,
                [$limit, $this->maxAttempts],
            );
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): int => $work($tx))
            : $work($db);
    }

    public function ack(ConnectionInterface $db, string $eventId, string $leaseOwner): bool
    {
        $affected = $db->update(
            <<<SQL
                UPDATE {$this->eventsTable}
                   SET status = 'sent',
                       processed_at = pg_catalog.clock_timestamp(),
                       lease_owner = NULL,
                       lease_expires_at = NULL,
                       last_error = NULL
                 WHERE event_id = CAST(? AS uuid)
                   AND status = 'processing'
                   AND lease_owner = ?
                   AND lease_expires_at > pg_catalog.clock_timestamp()
                SQL,
            [$eventId, $leaseOwner],
        );

        return $affected === 1;
    }

    public function fail(
        ConnectionInterface $db,
        string $eventId,
        string $leaseOwner,
        string $error,
        ?int $backoffSeconds = null,
        int $attempt = 1,
    ): bool {
        $delay = $backoffSeconds ?? EqualJitterBackoff::delaySeconds(
            max(1, $attempt),
            EqualJitterBackoff::DEFAULT_BASE_MS,
            EqualJitterBackoff::DEFAULT_CAP_MS,
        );
        if ($delay < 0) {
            throw new InvalidArgumentException('ClassicOutboxDriver backoffSeconds must be >= 0.');
        }

        $redacted = substr($error, 0, 512);
        $affected = $db->update(
            <<<SQL
                UPDATE {$this->eventsTable}
                   SET status = CASE WHEN attempts >= CAST(? AS integer) THEN 'failed' ELSE 'pending' END,
                       lease_owner = NULL,
                       lease_expires_at = NULL,
                       available_at = pg_catalog.clock_timestamp() + pg_catalog.make_interval(secs => CAST(? AS integer)),
                       last_error = ?
                 WHERE event_id = CAST(? AS uuid)
                   AND status = 'processing'
                   AND lease_owner = ?
                   AND lease_expires_at > pg_catalog.clock_timestamp()
                SQL,
            [$this->maxAttempts, $delay, $redacted, $eventId, $leaseOwner],
        );

        return $affected === 1;
    }

    /**
     * Records consumer deduplication receipt in `sys_outbox_receipts`.
     * Returns true when newly recorded, false when already present (duplicate).
     */
    public function recordReceipt(ConnectionInterface $db, string $consumer, string $eventId): bool
    {
        if ($consumer === '') {
            throw new InvalidArgumentException('Consumer identifier cannot be empty.');
        }

        $affected = $db->affectingStatement(
            <<<SQL
                INSERT INTO {$this->receiptsTable} (consumer, event_id, received_at)
                VALUES (?, CAST(? AS uuid), pg_catalog.clock_timestamp())
                ON CONFLICT (consumer, event_id) DO NOTHING
                SQL,
            [$consumer, $eventId],
        );

        return $affected === 1;
    }

    public function hasReceipt(ConnectionInterface $db, string $consumer, string $eventId): bool
    {
        if ($consumer === '') {
            throw new InvalidArgumentException('Consumer identifier cannot be empty.');
        }

        $row = $db->selectOne(
            "SELECT 1 AS present FROM {$this->receiptsTable} WHERE consumer = ? AND event_id = CAST(? AS uuid)",
            [$consumer, $eventId],
            false,
        );

        return $row !== null;
    }

    public function purgeSent(
        ConnectionInterface $db,
        int $olderThanSeconds = self::DEFAULT_RETENTION_SECONDS,
        int $limit = 1000,
    ): int {
        if ($olderThanSeconds < 0 || $limit < 1) {
            throw new InvalidArgumentException('ClassicOutboxDriver purge parameters are invalid.');
        }

        $work = function (ConnectionInterface $tx) use ($olderThanSeconds, $limit): int {
            return $tx->delete(
                <<<SQL
                    WITH expired AS (
                        SELECT e.event_id
                          FROM {$this->eventsTable} e
                         WHERE e.status = 'sent'
                           AND e.processed_at <= pg_catalog.clock_timestamp() - pg_catalog.make_interval(secs => CAST(? AS integer))
                         ORDER BY e.processed_at ASC
                         LIMIT CAST(? AS integer)
                           FOR UPDATE OF e SKIP LOCKED
                    )
                    DELETE FROM {$this->eventsTable} target
                     USING expired ex
                     WHERE target.event_id = ex.event_id
                    SQL,
                [$olderThanSeconds, $limit],
            );
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): int => $work($tx))
            : $work($db);
    }

    public function purgeReceipts(
        ConnectionInterface $db,
        int $olderThanSeconds = self::DEFAULT_RETENTION_SECONDS,
        int $limit = 1000,
    ): int {
        if ($olderThanSeconds < 0 || $limit < 1) {
            throw new InvalidArgumentException('ClassicOutboxDriver receipt purge parameters are invalid.');
        }

        $work = function (ConnectionInterface $tx) use ($olderThanSeconds, $limit): int {
            return $tx->delete(
                <<<SQL
                    WITH expired AS (
                        SELECT r.consumer, r.event_id
                          FROM {$this->receiptsTable} r
                         WHERE r.received_at <= pg_catalog.clock_timestamp() - pg_catalog.make_interval(secs => CAST(? AS integer))
                         ORDER BY r.received_at ASC
                         LIMIT CAST(? AS integer)
                           FOR UPDATE OF r SKIP LOCKED
                    )
                    DELETE FROM {$this->receiptsTable} target
                     USING expired ex
                     WHERE target.consumer = ex.consumer
                       AND target.event_id = ex.event_id
                    SQL,
                [$olderThanSeconds, $limit],
            );
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): int => $work($tx))
            : $work($db);
    }

    private static function hydrateEvent(mixed $row): ClassicOutboxEvent
    {
        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        if (! is_string($data['event_id'] ?? null)
            || ! is_numeric($data['seq'] ?? null)
            || ! is_string($data['installation_id'] ?? null)
            || ! is_string($data['scope_type'] ?? null)
            || ! is_string($data['scope_id'] ?? null)
            || ! is_string($data['ordering_key'] ?? null)
            || ! is_string($data['event_type'] ?? null)
            || ! is_string($data['status'] ?? null)
            || ! is_numeric($data['attempts'] ?? null)
            || ! is_string($data['available_at'] ?? null)
            || ! is_string($data['created_at'] ?? null)
        ) {
            throw new LogicException('Classic outbox returned an invalid event row.');
        }

        $payloadRaw = $data['payload'] ?? '{}';
        /** @var array<string, mixed> $payload */
        $payload = is_string($payloadRaw)
            ? json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR)
            : (is_array($payloadRaw) ? $payloadRaw : []);

        return new ClassicOutboxEvent(
            eventId: $data['event_id'],
            seq: (int) $data['seq'],
            installationId: $data['installation_id'],
            scopeType: $data['scope_type'],
            scopeId: $data['scope_id'],
            orderingKey: $data['ordering_key'],
            eventType: $data['event_type'],
            payload: $payload,
            status: $data['status'],
            attempts: (int) $data['attempts'],
            leaseOwner: isset($data['lease_owner']) && is_string($data['lease_owner']) ? $data['lease_owner'] : null,
            leaseExpiresAtRaw: isset($data['lease_expires_at']) && is_string($data['lease_expires_at']) ? $data['lease_expires_at'] : null,
            availableAtRaw: $data['available_at'],
            lastError: isset($data['last_error']) && is_string($data['last_error']) ? $data['last_error'] : null,
            createdAtRaw: $data['created_at'],
        );
    }
}
