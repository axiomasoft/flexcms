<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Schema\TableNames;
use DateTimeImmutable;
use DateTimeZone;
use FlexStore\Storefront\Data\DeliveryAttempt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Host-side attempt-fenced dispatcher over `cmz_outbox_messages` for `sales.order_placed` (T16 W1 MVP).
 *
 * Enforces:
 * - Zero extra tables (works exclusively on existing `cmz_outbox_messages`);
 * - 300s lease per claim, max 3 automatic attempts (no 4th claim/send);
 * - 30s delay after A1 transient failure, 60s delay after A2 transient failure;
 * - Conditional CAS completion fenced by `(id, attempts, delivered_at IS NULL, available_at = leaseUntil AND available_at > now)`;
 * - `needs_review` encoded as `delivered_at IS NULL, available_at = 'infinity', last_error = <safe_code>`;
 * - Operator manual GET-only reconciliation with WAL-gap / missing-order protection (N15 / J8).
 */
final readonly class OutboxDispatcher
{
    public const int MAX_ATTEMPTS = 3;
    public const int LEASE_SECONDS = 300;

    public function __construct(
        private TableNames $tables,
        private ConnectionResolverInterface $connections,
        private DeliveryContext $context,
        private OrderPlacedConsumer $consumer,
        private SignedExchange $exchange,
    ) {}

    public static function backoffSeconds(int $attempt): int
    {
        return match ($attempt) {
            1 => 30,
            2 => 60,
            default => 0,
        };
    }

    /**
     * @param  ?callable(object): bool  $simulateCrashAfterClaim  Return true to simulate a worker crash holding the lease
     * @param  ?callable(object, string): void  $beforeWriteBack  Hook invoked right before conditional CAS update (for LateWorker tests)
     * @return array{
     *     reaped: list<array{id: int, eventId: string, attempts: int}>,
     *     claimed: int,
     *     delivered: int,
     *     deferred: int,
     *     needsReview: int,
     *     ownershipLost: int,
     *     crashed: int,
     *     traces: list<array<string, mixed>>,
     *     outcomes: list<array<string, mixed>>
     * }
     */
    public function relay(
        int $batch = 10,
        ?DateTimeImmutable $now = null,
        ?callable $simulateCrashAfterClaim = null,
        ?callable $beforeWriteBack = null,
    ): array {
        if ($batch < 1 || $batch > 1000) {
            throw new InvalidArgumentException('Batch must be between 1 and 1000.');
        }

        $connection = $this->connections->connection($this->tables->connection());
        if ($connection->transactionLevel() > 0) {
            throw new LogicException('OutboxDispatcher must run outside a database transaction.');
        }

        $nowUtc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $nowSql = $nowUtc->format('Y-m-d H:i:s.uP');
        $table = $this->tables->table('outbox_messages');

        // 1) Transition expired 3rd-attempt leases directly to needs_review without a 4th claim or send.
        $reaped = $this->reapExpiredThirdLeases($connection, $table, $nowSql);

        // 2) Claim ready rows with attempts < MAX_ATTEMPTS atomically with FOR UPDATE SKIP LOCKED.
        $rows = $connection->select(<<<SQL
            with ready as (
                select id from {$table}
                where type = ?
                  and delivered_at is null
                  and attempts < ?
                  and available_at <= ?::timestamptz
                order by id
                limit ?
                for update skip locked
            )
            update {$table} m
            set attempts = m.attempts + 1,
                available_at = (?::timestamptz) + make_interval(secs => ?)
            from ready
            where m.id = ready.id
            returning m.id, m.event_id, m.type, m.version, m.aggregate_ref,
                      m.payload::text as payload, m.occurred_at, m.attempts, m.available_at::text as lease_until
            SQL, [
                OrderPlacedConsumer::EVENT_TYPE,
                self::MAX_ATTEMPTS,
                $nowSql,
                $batch,
                $nowSql,
                self::LEASE_SECONDS,
            ], useReadPdo: false);

        usort($rows, static fn (object $a, object $b): int => (int) $a->id <=> (int) $b->id);

        $delivered = 0;
        $deferred = 0;
        $needsReview = 0;
        $ownershipLost = 0;
        $crashed = 0;
        $traces = [];
        $outcomes = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $attempt = (int) $row->attempts;
            $eventId = (string) $row->event_id;
            $leaseUntil = (string) $row->lease_until;

            if ($simulateCrashAfterClaim !== null && $simulateCrashAfterClaim($row) === true) {
                ++$crashed;
                $outcomes[] = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt, 'result' => 'crashed_after_claim'];
                continue;
            }

            $claimedEpoch = $this->consumer->currentRestoreEpoch() ?? '';
            $event = $this->hydrateEvent($row);

            $outcomeKind = 'delivered';
            $errorCode = null;
            $permanent = false;
            $receipt = null;

            try {
                $runResult = $this->context->run(
                    $eventId,
                    $attempt,
                    $claimedEpoch,
                    $nowUtc,
                    fn () => $this->consumer->consume($event),
                    $traces,
                );
                $receipt = $runResult['receipt'];
            } catch (DeliveryException $e) {
                $outcomeKind = ($e->permanent || $attempt >= self::MAX_ATTEMPTS) ? 'needs_review' : 'deferred';
                $permanent = $e->permanent;
                $errorCode = $e->permanent ? $e->reasonCode : ($attempt >= self::MAX_ATTEMPTS ? 'max_attempts_exceeded' : $e->reasonCode);
            } catch (Throwable) {
                $outcomeKind = $attempt >= self::MAX_ATTEMPTS ? 'needs_review' : 'deferred';
                $errorCode = $attempt >= self::MAX_ATTEMPTS ? 'max_attempts_exceeded' : 'transport_error';
            }

            $writeNow = $nowUtc;
            if ($beforeWriteBack !== null) {
                $overrideNow = $beforeWriteBack($row, $outcomeKind);
                if ($overrideNow instanceof DateTimeImmutable) {
                    $writeNow = $overrideNow->setTimezone(new DateTimeZone('UTC'));
                }
            }

            // Re-verify epoch hasn't advanced while running before marking delivered.
            if ($outcomeKind === 'delivered') {
                $latestEpoch = $this->consumer->currentRestoreEpoch();
                if ($latestEpoch === null || !hash_equals($latestEpoch, $claimedEpoch)) {
                    $outcomeKind = 'needs_review';
                    $errorCode = 'stale_epoch';
                    $permanent = true;
                }
            }

            $writeNowSql = $writeNow->format('Y-m-d H:i:s.uP');
            if ($outcomeKind === 'delivered') {
                $affected = $this->finishOwned($connection, $table, $id, $attempt, $leaseUntil, $writeNowSql);
                if ($affected === 1) {
                    ++$delivered;
                    $outcomes[] = [
                        'id' => $id, 'eventId' => $eventId, 'attempt' => $attempt,
                        'result' => 'delivered', 'receiptId' => $receipt?->receiptId,
                    ];
                } else {
                    ++$ownershipLost;
                    $outcomes[] = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt, 'result' => 'ownership_lost'];
                }
            } elseif ($outcomeKind === 'deferred') {
                $delay = self::backoffSeconds($attempt);
                $affected = $this->deferOwned($connection, $table, $id, $attempt, $leaseUntil, $writeNowSql, $delay, $errorCode ?? 'transport_error');
                if ($affected === 1) {
                    ++$deferred;
                    $outcomes[] = [
                        'id' => $id, 'eventId' => $eventId, 'attempt' => $attempt,
                        'result' => 'deferred', 'delaySeconds' => $delay, 'code' => $errorCode,
                    ];
                } else {
                    ++$ownershipLost;
                    $outcomes[] = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt, 'result' => 'ownership_lost'];
                }
            } else {
                $affected = $this->stopOwned($connection, $table, $id, $attempt, $leaseUntil, $writeNowSql, $errorCode ?? 'max_attempts_exceeded');
                if ($affected === 1) {
                    ++$needsReview;
                    $outcomes[] = [
                        'id' => $id, 'eventId' => $eventId, 'attempt' => $attempt,
                        'result' => 'needs_review', 'code' => $errorCode, 'permanent' => $permanent,
                    ];
                } else {
                    ++$ownershipLost;
                    $outcomes[] = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt, 'result' => 'ownership_lost'];
                }
            }
        }

        return [
            'reaped' => $reaped,
            'claimed' => count($rows),
            'delivered' => $delivered,
            'deferred' => $deferred,
            'needsReview' => $needsReview,
            'ownershipLost' => $ownershipLost,
            'crashed' => $crashed,
            'traces' => $traces,
            'outcomes' => $outcomes,
        ];
    }

    /**
     * Operator manual reconciliation (N15 / J8): issues a fresh signed GET (never POST),
     * verifies the receipt against local order & canonical event hash, and CAS-marks delivered.
     *
     * Works while automatic sending is paused/disabled. Blocks if the receiver has a receipt
     * for an order missing from the restored local DB (WAL gap).
     *
     * @return array{
     *     status: string,
     *     code: string,
     *     eventId: string,
     *     orderId: string,
     *     deliveryId: string,
     *     attemptId: string,
     *     receiptId: ?string,
     *     eventSha256: string,
     *     epoch: string,
     *     casUpdated: int
     * }
     */
    public function reconcile(string $eventId, string $orderId, ?DateTimeImmutable $now = null): array
    {
        $connection = $this->connections->connection($this->tables->connection());
        if ($connection->transactionLevel() > 0) {
            throw new LogicException('Reconciliation must run outside a database transaction.');
        }

        $nowUtc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $currentEpoch = $this->consumer->currentRestoreEpoch();
        if ($currentEpoch === null) {
            throw DeliveryException::permanent('stale_epoch');
        }

        $attempt = $this->consumer->buildAttempt($eventId, $orderId, 0, $currentEpoch, $nowUtc);

        try {
            $lookup = $this->exchange->lookup($attempt);
        } catch (DeliveryException $e) {
            return [
                'status' => 'needs_review',
                'code' => in_array($e->reasonCode, ['hash_mismatch', 'receipt_mismatch', 'invalid_signature'], true) ? 'receipt_mismatch' : $e->reasonCode,
                'eventId' => $eventId,
                'orderId' => $orderId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'receiptId' => null,
                'eventSha256' => $attempt->eventSha256,
                'epoch' => $currentEpoch,
                'casUpdated' => 0,
            ];
        }

        if (!$lookup->found || $lookup->receipt === null) {
            return [
                'status' => 'needs_review',
                'code' => 'receipt_mismatch',
                'eventId' => $eventId,
                'orderId' => $orderId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'receiptId' => null,
                'eventSha256' => $attempt->eventSha256,
                'epoch' => $currentEpoch,
                'casUpdated' => 0,
            ];
        }

        $receipt = $lookup->receipt;

        // Check local order existence (WAL gap detection: receipt exists externally, order missing locally).
        $table = $this->tables->table('outbox_messages');
        $outboxRow = $connection->table($table)->where('event_id', $eventId)->first();
        try {
            $this->consumer->assertLocalOrderMatchesStore($orderId);
        } catch (DeliveryException) {
            return [
                'status' => 'blocked',
                'code' => 'blocked_missing_order',
                'eventId' => $eventId,
                'orderId' => $orderId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'receiptId' => $receipt->receiptId,
                'eventSha256' => $attempt->eventSha256,
                'epoch' => $currentEpoch,
                'casUpdated' => 0,
            ];
        }

        if ($outboxRow === null) {
            return [
                'status' => 'blocked',
                'code' => 'blocked_missing_order',
                'eventId' => $eventId,
                'orderId' => $orderId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'receiptId' => $receipt->receiptId,
                'eventSha256' => $attempt->eventSha256,
                'epoch' => $currentEpoch,
                'casUpdated' => 0,
            ];
        }

        // Verify epoch did not change during GET before CAS update.
        $afterEpoch = $this->consumer->currentRestoreEpoch();
        if ($afterEpoch === null || !hash_equals($afterEpoch, $currentEpoch)) {
            return [
                'status' => 'needs_review',
                'code' => 'stale_epoch',
                'eventId' => $eventId,
                'orderId' => $orderId,
                'deliveryId' => $attempt->deliveryId,
                'attemptId' => $attempt->attemptId,
                'receiptId' => $receipt->receiptId,
                'eventSha256' => $attempt->eventSha256,
                'epoch' => $currentEpoch,
                'casUpdated' => 0,
            ];
        }

        $affected = $connection->update(
            "update {$table} set delivered_at = ?::timestamptz, last_error = null where event_id = ? and delivered_at is null",
            [$nowUtc->format('Y-m-d H:i:s.uP'), $eventId],
        );

        return [
            'status' => 'delivered',
            'code' => 'reconciled',
            'eventId' => $eventId,
            'orderId' => $orderId,
            'deliveryId' => $attempt->deliveryId,
            'attemptId' => $attempt->attemptId,
            'receiptId' => $receipt->receiptId,
            'eventSha256' => $receipt->eventSha256,
            'epoch' => $currentEpoch,
            'casUpdated' => $affected,
        ];
    }

    /**
     * Rejects a delayed but validly signed response from a previous restore epoch (N15 step 2).
     *
     * @param  array<string, string>  $headers
     */
    public function applyCapturedResponse(
        DeliveryAttempt $attempt,
        string $method,
        int $status,
        array $headers,
        string $rawBody,
        DateTimeImmutable $now,
    ): void {
        $currentEpoch = $this->consumer->currentRestoreEpoch();
        if ($currentEpoch === null) {
            throw DeliveryException::permanent('stale_epoch_response', $status);
        }
        $this->exchange->verifyCapturedResponse($attempt, $method, $status, $headers, $rawBody, $now, $currentEpoch);
    }

    /** @return list<array{id: int, eventId: string, attempts: int}> */
    private function reapExpiredThirdLeases(ConnectionInterface $connection, string $table, string $nowSql): array
    {
        $rows = $connection->select(<<<SQL
            update {$table}
            set available_at = 'infinity'::timestamptz,
                last_error = 'lease_exhausted_needs_review'
            where type = ?
              and delivered_at is null
              and attempts >= ?
              and available_at <= ?::timestamptz
              and available_at < 'infinity'::timestamptz
            returning id, event_id, attempts
            SQL, [OrderPlacedConsumer::EVENT_TYPE, self::MAX_ATTEMPTS, $nowSql], useReadPdo: false);

        return array_map(static fn (object $r): array => [
            'id' => (int) $r->id,
            'eventId' => (string) $r->event_id,
            'attempts' => (int) $r->attempts,
        ], $rows);
    }

    private function finishOwned(
        ConnectionInterface $connection,
        string $table,
        int $id,
        int $attempts,
        string $leaseUntil,
        string $nowSql,
    ): int {
        return $connection->update(<<<SQL
            update {$table}
            set delivered_at = ?::timestamptz,
                last_error = null
            where id = ?
              and attempts = ?
              and delivered_at is null
              and available_at = ?::timestamptz
              and available_at > ?::timestamptz
            SQL, [$nowSql, $id, $attempts, $leaseUntil, $nowSql]);
    }

    private function deferOwned(
        ConnectionInterface $connection,
        string $table,
        int $id,
        int $attempts,
        string $leaseUntil,
        string $nowSql,
        int $delaySeconds,
        string $safeError,
    ): int {
        return $connection->update(<<<SQL
            update {$table}
            set available_at = (?::timestamptz) + make_interval(secs => ?),
                last_error = ?
            where id = ?
              and attempts = ?
              and delivered_at is null
              and available_at = ?::timestamptz
              and available_at > ?::timestamptz
            SQL, [$nowSql, $delaySeconds, $safeError, $id, $attempts, $leaseUntil, $nowSql]);
    }

    private function stopOwned(
        ConnectionInterface $connection,
        string $table,
        int $id,
        int $attempts,
        string $leaseUntil,
        string $nowSql,
        string $safeError,
    ): int {
        return $connection->update(<<<SQL
            update {$table}
            set available_at = 'infinity'::timestamptz,
                last_error = ?
            where id = ?
              and attempts = ?
              and delivered_at is null
              and available_at = ?::timestamptz
              and available_at > ?::timestamptz
            SQL, [$safeError, $id, $attempts, $leaseUntil, $nowSql]);
    }

    private function hydrateEvent(object $row): IntegrationEvent
    {
        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

        return new IntegrationEvent(
            (string) $row->event_id,
            (string) $row->type,
            (int) $row->version,
            (string) $row->aggregate_ref,
            is_array($payload) ? $payload : [],
            new DateTimeImmutable((string) $row->occurred_at),
        );
    }
}
