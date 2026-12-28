<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use Closure;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Schema\TableNames;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\WorkScopeRunner;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Data\DeliveryAttempt;
use FlexStore\Storefront\Data\ReceiverReceipt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Str;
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
     * @param  ?callable(object, string): mixed  $beforeWriteBack  Hook invoked right before conditional CAS update (for LateWorker tests)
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
        // Reaping and claiming span the entire installation, including sites outside the caller's scope.
        if (app()->bound(SiteScope::class) || app(SiteDataContext::class)->has()) {
            throw new Denied('store_restricted');
        }
        if ($batch < 1 || $batch > 1000) {
            throw new InvalidArgumentException('Batch must be between 1 and 1000.');
        }

        $connection = $this->connections->connection($this->tables->connection());
        if ($connection->transactionLevel() > 0) {
            throw new LogicException('OutboxDispatcher must run outside a database transaction.');
        }

        $table = $this->tables->table('outbox_messages');
        /**
         * @var array{
         *     object{installation_id: string, restore_epoch: string},
         *     DateTimeImmutable,
         *     list<array{id: int, eventId: string, attempts: int}>,
         *     list<object{id: int|string, event_id: string, type: string, version: int|string, aggregate_ref: string, payload: string, occurred_at: string, attempts: int|string, available_at: string, lease_until: string}>
         * }
         */
        $claimed = $this->write($connection, function () use ($connection, $table, $batch, $now): array {
            $marker = $this->consumer->installation($connection, lock: true) ?? throw DeliveryException::permanent('stale_epoch');
            $nowUtc = $now ?? $this->databaseNow($connection);
            $nowSql = $nowUtc->format('Y-m-d H:i:s.uP');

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
                          m.payload::text as payload, m.occurred_at, m.attempts, m.available_at, m.available_at::text as lease_until
                SQL, [
                OrderPlacedConsumer::EVENT_TYPE,
                self::MAX_ATTEMPTS,
                $nowSql,
                $batch,
                $nowSql,
                self::LEASE_SECONDS,
            ], useReadPdo: false);

            return [$marker, $nowUtc, $reaped, $rows];
        });
        [$marker, $nowUtc, $reaped, $rows] = $claimed;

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
            $eventId = $row->event_id;

            if ($simulateCrashAfterClaim !== null && $simulateCrashAfterClaim($row) === true) {
                $crashed++;
                $outcomes[] = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt, 'result' => 'crashed_after_claim'];

                continue;
            }

            $claimedEpoch = $marker->restore_epoch;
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
                $receipt = $runResult['receipt'] ?? throw DeliveryException::permanent('receipt_mismatch');
            } catch (DeliveryException $e) {
                $outcomeKind = ($e->permanent || $attempt >= self::MAX_ATTEMPTS) ? 'needs_review' : 'deferred';
                $permanent = $e->permanent;
                $errorCode = $e->permanent ? $e->reasonCode : ($attempt >= self::MAX_ATTEMPTS ? 'max_attempts_exceeded' : $e->reasonCode);
            } catch (Throwable) {
                $outcomeKind = $attempt >= self::MAX_ATTEMPTS ? 'needs_review' : 'deferred';
                $errorCode = $attempt >= self::MAX_ATTEMPTS ? 'max_attempts_exceeded' : 'transport_error';
            }

            $override = $beforeWriteBack !== null ? $beforeWriteBack($row, $outcomeKind) : null;
            $code = $this->complete(
                $connection, $marker, $row, $eventId, substr($event->aggregateRef, 6),
                $override instanceof DateTimeImmutable ? $override : $now, $outcomeKind, $errorCode,
            );
            $outcome = ['id' => $id, 'eventId' => $eventId, 'attempt' => $attempt];
            if ($code !== $outcomeKind) {
                $ownershipLost++;
                $outcomes[] = $outcome + ['result' => 'ownership_lost', 'code' => $code];
            } elseif ($code === 'delivered') {
                assert($receipt !== null);
                $delivered++;
                $outcomes[] = $outcome + ['result' => $code, 'receiptId' => $receipt->receiptId];
            } elseif ($code === 'deferred') {
                $deferred++;
                $outcomes[] = $outcome + ['result' => $code, 'delaySeconds' => self::backoffSeconds($attempt), 'code' => $errorCode];
            } else {
                $needsReview++;
                $outcomes[] = $outcome + ['result' => $code, 'code' => $errorCode, 'permanent' => $permanent];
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

        $marker = $this->consumer->installation($connection) ?? throw DeliveryException::permanent('stale_epoch');
        if (app()->bound(SiteScope::class)) {
            $this->consumer->assertLocalOrderMatchesStore($orderId, $marker->installation_id);
        }
        $attempt = $this->consumer->buildAttempt($eventId, $orderId, 0, $marker->restore_epoch, $now ?? $this->databaseNow($connection));
        $result = [
            'eventId' => $eventId, 'orderId' => $orderId,
            'deliveryId' => $attempt->deliveryId, 'attemptId' => $attempt->attemptId,
            'receiptId' => null, 'eventSha256' => $attempt->eventSha256,
            'epoch' => $marker->restore_epoch, 'casUpdated' => 0,
        ];

        if (! Str::isUuid($eventId)) {
            return $result + ['status' => 'needs_review', 'code' => 'invalid_receiver_target'];
        }
        // A new claim during GET must invalidate this snapshot even if it has since expired.
        $snapshot = $connection->table($this->tables->table('outbox_messages'))->useWritePdo()
            ->where('event_id', $eventId)->first(['id', 'attempts', 'available_at']);
        try {
            $lookup = $this->exchange->lookup($attempt);
        } catch (DeliveryException $e) {
            $code = in_array($e->reasonCode, ['hash_mismatch', 'invalid_signature'], true) ? 'receipt_mismatch' : $e->reasonCode;

            return $result + ['status' => 'needs_review', 'code' => $code];
        }
        if (! $lookup->found || ! $lookup->receipt instanceof ReceiverReceipt) {
            return $result + ['status' => 'needs_review', 'code' => 'receipt_mismatch'];
        }

        $result['receiptId'] = $lookup->receipt->receiptId;
        $code = $this->complete($connection, $marker, $snapshot, $eventId, $orderId, $now, 'reconciled');
        $result['casUpdated'] = $code === 'reconciled' ? 1 : 0;
        $status = match ($code) {
            'reconciled', 'already_delivered' => 'delivered',
            'blocked_missing_order' => 'blocked',
            default => 'needs_review',
        };

        return $result + ['status' => $status, 'code' => $code];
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

        return array_values(array_map(static function (mixed $r): array {
            assert(is_object($r) && property_exists($r, 'id') && property_exists($r, 'event_id') && property_exists($r, 'attempts'));

            return [
                'id' => is_int($r->id) || is_string($r->id) ? (int) $r->id : 0,
                'eventId' => is_string($r->event_id) ? $r->event_id : '',
                'attempts' => is_int($r->attempts) || is_string($r->attempts) ? (int) $r->attempts : 0,
            ];
        }, $rows));
    }

    /**
     * Host relay and isolated recovery have no site principal. Keep any admitted site write inside its transaction.
     *
     * @param  Closure(): mixed  $work
     */
    private function write(ConnectionInterface $connection, Closure $work): mixed
    {
        return $connection->transaction(function () use ($connection, $work) {
            $dataContext = app(SiteDataContext::class);
            if (! $dataContext->has()) {
                return $work();
            }
            $scope = $dataContext->current();

            return app(WorkScopeRunner::class)->run($scope, function () use ($scope, $connection, $work) {
                app(CurrentWorkScope::class)->assert($scope, $connection);

                return $work();
            });
        });
    }

    private function databaseNow(ConnectionInterface $connection): DateTimeImmutable
    {
        $row = $connection->selectOne('select clock_timestamp() as instant', [], false);
        assert(is_object($row) && property_exists($row, 'instant') && is_string($row->instant));

        return (new DateTimeImmutable($row->instant))->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * All response paths serialize with RotateRestoreEpoch in marker -> event order.
     *
     * @param  object{installation_id: string, restore_epoch: string}  $marker
     * @param  'delivered'|'deferred'|'needs_review'|'reconciled'  $action
     */
    private function complete(
        ConnectionInterface $connection,
        object $marker,
        ?object $snapshot,
        string $eventId,
        string $orderId,
        ?DateTimeImmutable $now,
        string $action,
        ?string $errorCode = null,
    ): string {
        $result = $this->write($connection, function () use ($connection, $marker, $snapshot, $eventId, $orderId, $now, $action, $errorCode): string {
            $locked = $this->consumer->installation($connection, $marker->installation_id, lock: true);
            if ($locked === null || ! hash_equals($marker->restore_epoch, $locked->restore_epoch)) {
                return 'stale_epoch';
            }

            $table = $this->tables->table('outbox_messages');
            $row = $connection->table($table)->where('event_id', $eventId)->lockForUpdate()->first();
            if ($row === null) {
                return 'blocked_missing_order';
            }
            if ($snapshot === null || ! property_exists($snapshot, 'id') || ! property_exists($snapshot, 'attempts') || ! property_exists($snapshot, 'available_at') || $row->id !== $snapshot->id) {
                return 'ownership_lost';
            }
            $manual = $action === 'reconciled';
            if (! $manual && (
                ! property_exists($snapshot, 'type') || ! property_exists($snapshot, 'version')
                || ! property_exists($snapshot, 'aggregate_ref') || ! property_exists($snapshot, 'payload')
                || $row->type !== $snapshot->type || $row->version !== $snapshot->version
                || $row->aggregate_ref !== $snapshot->aggregate_ref || $row->payload !== $snapshot->payload
            )) {
                return 'ownership_lost';
            }
            // A preflight rejection may park only the unchanged, invalid event it claimed.
            $rejected = $action === 'needs_review' && in_array($errorCode, [
                'unsupported_event_version', 'invalid_event_payload', 'missing_order',
            ], true);
            if (! $rejected) {
                $rowPayload = is_string($row->payload) ? json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR) : null;
                $rowVersion = is_int($row->version) || is_string($row->version) ? (int) $row->version : 0;
                if ($row->type !== OrderPlacedConsumer::EVENT_TYPE || $rowVersion !== OrderPlacedConsumer::EVENT_VERSION
                    || $row->aggregate_ref !== 'order:'.$orderId
                    || ! is_array($rowPayload) || ($rowPayload['order_id'] ?? null) !== $orderId) {
                    return 'receipt_mismatch';
                }
                try {
                    $this->consumer->assertLocalOrderMatchesStore($orderId, $marker->installation_id);
                } catch (DeliveryException) {
                    return 'blocked_missing_order';
                }
            }
            if ($row->delivered_at !== null) {
                return $manual ? 'already_delivered' : 'ownership_lost';
            }
            // clock_timestamp(), unlike transaction_timestamp(), includes both lock waits.
            // An explicit timeline can advance the lease clock, never extend an expired lease.
            $clock = $this->databaseNow($connection);
            $instant = max($now ?? $clock, $clock)->format('Y-m-d H:i:s.uP');
            $cas = $connection->table($table)->where('id', $snapshot->id)->where('event_id', $eventId)
                ->whereNull('delivered_at')->where('attempts', $snapshot->attempts)
                ->where('available_at', $snapshot->available_at);
            if ($manual) {
                $cas->whereRaw("(attempts = 0 or available_at = 'infinity'::timestamptz or available_at <= ?::timestamptz)", [$instant]);
            } else {
                $cas->whereRaw('available_at > greatest(?::timestamptz, clock_timestamp())', [$instant]);
            }
            $snapshotAttempts = is_int($snapshot->attempts) || is_string($snapshot->attempts) ? (int) $snapshot->attempts : 0;
            $changes = match ($action) {
                'reconciled', 'delivered' => ['delivered_at' => $instant, 'last_error' => null],
                'needs_review' => ['available_at' => 'infinity', 'last_error' => $errorCode],
                'deferred' => [
                    'available_at' => ($now ?? $clock)->modify('+'.self::backoffSeconds($snapshotAttempts).' seconds')->format('Y-m-d H:i:s.uP'),
                    'last_error' => $errorCode,
                ],
            };

            return $cas->update($changes) === 1 ? $action : 'ownership_lost';
        });
        assert(is_string($result));

        return $result;
    }

    /**
     * @param  object{event_id: string, type: string, version: int|string, aggregate_ref: string, payload: string, occurred_at: string}  $row
     */
    private function hydrateEvent(object $row): IntegrationEvent
    {
        $decoded = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $payload */
        $payload = is_array($decoded) ? $decoded : [];

        return new IntegrationEvent(
            $row->event_id,
            $row->type,
            (int) $row->version,
            $row->aggregate_ref,
            $payload,
            new DateTimeImmutable($row->occurred_at),
        );
    }
}
