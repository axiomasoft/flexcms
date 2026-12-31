<?php

declare(strict_types=1);

namespace Flex\Outbox\Consumer;

use Closure;
use DateTimeImmutable;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Outbox\Contracts\ConsumedDelivery;
use Flex\Outbox\Contracts\ConsumerHandlerInterface;
use Flex\Outbox\DirtySet\RuntimePoisonedException;
use Flex\Outbox\Writer\OutboxIoInTransactionException;
use Generator;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Fenced outbox delivery consumer enforcing:
 * - MAX_ATTEMPTS = 12 synchronized with SQL claim/fail functions.
 * - Out-of-order stream gaps deferred via `releasedelivery` (decrementing `attempts` and
 *   incrementing `out_of_order_deferrals` so retry budget is never exhausted).
 * - Equal Jitter [B/2, B] retries and worker_leases fencing token verification.
 * - Zero handler execution inside open database transactions.
 */
final readonly class FencedConsumer
{
    public const int MAX_ATTEMPTS = 12;

    public const int DEFAULT_MAX_DEFERRALS = 120;

    public const int DEFAULT_LEASE_TTL_SECONDS = 30;

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private DeliverySettlement $settlement;

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public function __construct(
        private string $schema = 'integration',
        private int $maxDeferrals = self::DEFAULT_MAX_DEFERRALS,
        private bool $enforceOrdering = true,
        ?int $deferDelayOverrideSeconds = null,
        ?int $retryDelayOverrideSeconds = null,
        ?Closure $randomInt = null,
        private string $scopeColumn = 'scope_id',
        private bool $strictContiguity = false,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid consumer schema "%s".', $this->schema));
        }

        if (preg_match(self::IDENTIFIER_PATTERN, $this->scopeColumn) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid consumer scopeColumn "%s".', $this->scopeColumn));
        }

        if ($this->maxDeferrals < 1) {
            throw new InvalidArgumentException('maxDeferrals must be >= 1.');
        }
        $this->settlement = new DeliverySettlement($schema, $maxDeferrals, $deferDelayOverrideSeconds, $retryDelayOverrideSeconds, $randomInt);
    }

    public function consumeBatch(
        ConnectionInterface $db,
        ConsumerHandlerInterface $handler,
        string $workerId,
        int $limit = 50,
        ?WorkerLease $workerLease = null,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
        ?int $deadlineNs = null,
    ): ConsumeBatchResult {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('FencedConsumer::consumeBatch() must start outside any open transaction.');
        }

        $consumerName = $handler->consumerName();
        if ($consumerName === '' || $workerId === '' || $limit < 1) {
            throw new InvalidArgumentException('Consumer name, workerId, and positive limit are required.');
        }

        if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
            return new ConsumeBatchResult(0, 0, 0, 0, 0, deadlineReached: true);
        }

        $leaseManager = new WorkerLeaseManager($this->schema);
        $lease = $workerLease ?? $this->acquireDeliveryWorkerLease($db, $leaseManager, $consumerName, $workerId, $leaseTtlSeconds);
        $failedBatch = false;

        try {
            $claims = $this->claimsUntilDeadline($db, $consumerName, $workerId, $limit, $lease, $leaseTtlSeconds, $deadlineNs);
            $claimedCount = 0;
            $acked = 0;
            $deferred = 0;
            $failed = 0;
            $deadLettered = 0;

            /** @var array<string, int> $batchAckedSeq */
            $batchAckedSeq = [];

            foreach ($claims as $entry) {
                $claimedCount++;
                $delivery = $entry['delivery'];
                $envelope = $delivery->envelope;
                $streamKey = $envelope->orderingKey;

                $expiresTs = strtotime($lease->expiresAtRaw);
                if ($expiresTs !== false && $expiresTs - time() <= max(1, intdiv($leaseTtlSeconds, 2))) {
                    $renewed = $leaseManager->renew($db, $lease, $leaseTtlSeconds);
                    if ($renewed !== null) {
                        $lease = $renewed;
                    }
                }

                $currentAckedSeq = $batchAckedSeq[$streamKey] ?? $entry['lastAckedSeq'];
                $expectedNext = $currentAckedSeq + 1;
                $minOtherActive = $entry['minOtherActiveSeq'];
                $hasEarlierPending = $minOtherActive !== null
                    && $minOtherActive > $currentAckedSeq
                    && $minOtherActive < $envelope->orderingSeq;

                if ($this->enforceOrdering && ($hasEarlierPending || ($this->strictContiguity && $envelope->orderingSeq > $expectedNext))) {
                    $res = $this->releaseDelivery($db, $delivery, $lease);
                    $deferred++;
                    if ($res['newState'] === 'dead_letter') {
                        $deadLettered++;
                    }

                    continue;
                }

                /** @phpstan-ignore if.alwaysFalse */
                if (TransactionState::isOpen($db)) {
                    throw new OutboxIoInTransactionException('Consumer handler cannot execute inside an open transaction.');
                }

                $error = null;
                try {
                    $handler->handle($delivery);
                } catch (Throwable $e) {
                    $error = $e;
                }

                if ($error instanceof RuntimePoisonedException) {
                    throw $error;
                }
                /** @phpstan-ignore if.alwaysFalse */
                if (TransactionState::isOpen($db)) {
                    throw new RuntimePoisonedException('Consumer handler left an open database transaction.', 0, $error);
                }

                if ($error instanceof OutOfOrderDeliveryException) {
                    $res = $this->releaseDelivery($db, $delivery, $lease);
                    $deferred++;
                    if ($res['newState'] === 'dead_letter') {
                        $deadLettered++;
                    }

                    continue;
                }
                if ($error !== null) {
                    $res = $this->failDelivery($db, $delivery, $error, $lease);
                    $failed++;
                    if ($res['newState'] === 'dead_letter') {
                        $deadLettered++;
                    }

                    continue;
                }

                $ackedOk = $this->ackDelivery($db, $delivery, $lease);
                if (! $ackedOk) {
                    throw new WorkerLeaseLostException(sprintf(
                        'Lost lease fence while acknowledging delivery "%s" for consumer "%s".',
                        $delivery->deliveryId,
                        $consumerName,
                    ));
                }

                $acked++;
                $batchAckedSeq[$streamKey] = max($currentAckedSeq, $envelope->orderingSeq);
            }

            return new ConsumeBatchResult(
                claimedCount: $claimedCount,
                ackedCount: $acked,
                deferredCount: $deferred,
                failedCount: $failed,
                deadLetteredCount: $deadLettered,
                deadlineReached: $deadlineNs !== null && hrtime(true) >= $deadlineNs,
            );
        } catch (Throwable $e) {
            $failedBatch = true;
            throw $e;
        } finally {
            /** @phpstan-ignore booleanNot.alwaysTrue */
            if ($workerLease === null && ! TransactionState::isOpen($db)) {
                try {
                    $leaseManager->release($db, $lease);
                } catch (Throwable $releaseError) {
                    if (! $failedBatch) {
                        throw $releaseError;
                    }
                }
            }
        }
    }

    /**
     * @return Generator<int, array{delivery: ConsumedDelivery, lastAckedSeq: int, minOtherActiveSeq: ?int}>
     */
    private function claimsUntilDeadline(
        ConnectionInterface $db,
        string $consumerName,
        string $workerId,
        int $limit,
        WorkerLease $workerLease,
        int $leaseTtlSeconds,
        ?int $deadlineNs,
    ): Generator {
        if ($deadlineNs === null) {
            yield from $this->claimBatch($db, $consumerName, $workerId, $limit, $workerLease, $leaseTtlSeconds);

            return;
        }

        // Claim one delivery at a time so stopping at the deadline leaves no unstarted leases.
        for ($i = 0; $i < $limit && hrtime(true) < $deadlineNs; $i++) {
            $claimed = $this->claimBatch($db, $consumerName, $workerId, 1, $workerLease, $leaseTtlSeconds);
            if ($claimed === []) {
                return;
            }

            yield $claimed[0];
        }
    }

    private function acquireDeliveryWorkerLease(
        ConnectionInterface $db,
        WorkerLeaseManager $manager,
        string $consumerName,
        string $workerId,
        int $ttlSeconds,
    ): WorkerLease {
        $leaseKey = 'outbox:consumer:'.hash('sha256', $consumerName."\0".$workerId);

        return $manager->acquire($db, $leaseKey, $workerId, $ttlSeconds)
            ?? throw new WorkerLeaseLostException('Unable to acquire the delivery worker lease.');
    }

    /**
     * @return list<array{delivery: ConsumedDelivery, lastAckedSeq: int, minOtherActiveSeq: ?int}>
     */
    public function claimBatch(
        ConnectionInterface $db,
        string $consumerName,
        string $workerId,
        int $limit,
        WorkerLease $workerLease,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
    ): array {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('FencedConsumer::claimBatch() must run outside any open transaction.');
        }

        $qSchema = '"'.$this->schema.'"';

        try {
            /** @var list<mixed> $rows */
            $rows = $db->transaction(static function (ConnectionInterface $tx) use (
                $qSchema,
                $consumerName,
                $workerId,
                $leaseTtlSeconds,
                $limit,
                $workerLease,
            ): array {
                return $tx->select(
                    "SELECT * FROM {$qSchema}.claim_deliveries_v1(
                        CAST(? AS text),
                        CAST(? AS text),
                        CAST(? AS integer),
                        CAST(? AS integer),
                        CAST(? AS text),
                        CAST(? AS bigint)
                    )",
                    [
                        $consumerName,
                        $workerId,
                        $leaseTtlSeconds,
                        $limit,
                        $workerLease->leaseKey,
                        $workerLease->fencingToken,
                    ],
                    false,
                );
            });
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'worker_lease_fence_lost')) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while claiming deliveries for consumer "%s".',
                    $consumerName,
                ), 0, $e);
            }

            throw $e;
        }

        $result = [];
        foreach ($rows as $row) {
            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $payloadRaw = (string) ($data['payload_jcs'] ?? '{}');
            /** @var array<string, mixed> $payload */
            $payload = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);

            $envelope = new EventEnvelope(
                eventId: (string) $data['event_id'],
                eventType: (string) $data['event_type'],
                schemaVersion: (int) $data['schema_version'],
                occurredAt: new DateTimeImmutable((string) $data['occurred_at']),
                producerCell: (string) $data['producer_cell'],
                routingScope: (string) $data['routing_scope'],
                accountId: (string) $data['account_id'],
                scopeId: isset($data[$this->scopeColumn]) && is_string($data[$this->scopeColumn]) ? $data[$this->scopeColumn] : null,
                originScopeType: (string) $data['origin_scope_type'],
                originScopeId: (string) $data['origin_scope_id'],
                actorType: (string) $data['actor_type'],
                actorId: isset($data['actor_id']) && is_string($data['actor_id']) ? $data['actor_id'] : null,
                activeRoleId: isset($data['active_role_id']) && is_string($data['active_role_id']) ? $data['active_role_id'] : null,
                orderingKey: (string) $data['stream_key'],
                orderingSeq: (int) $data['stream_seq'],
                revision: (int) $data['revision'],
                payloadSha256: (string) $data['payload_digest'],
                traceparent: isset($data['traceparent']) && is_string($data['traceparent']) ? $data['traceparent'] : null,
                causationId: isset($data['causation_id']) && is_string($data['causation_id']) ? $data['causation_id'] : null,
                correlationId: isset($data['correlation_id']) && is_string($data['correlation_id']) ? $data['correlation_id'] : null,
                payload: $payload,
            );

            $delivery = new ConsumedDelivery(
                deliveryId: (string) $data['delivery_id'],
                deliveryCreatedAtRaw: (string) $data['delivery_created_at'],
                eventId: (string) $data['event_id'],
                eventCreatedAtRaw: (string) $data['event_created_at'],
                leaseToken: (string) $data['lease_token'],
                workerFencingToken: $workerLease->fencingToken,
                attempts: (int) $data['attempts'],
                outOfOrderDeferrals: (int) $data['out_of_order_deferrals'],
                envelope: $envelope,
                workerLeaseKey: $workerLease->leaseKey,
            );

            $minOther = isset($data['min_other_active_seq']) && is_numeric($data['min_other_active_seq'])
                ? (int) $data['min_other_active_seq']
                : null;

            $result[] = [
                'delivery' => $delivery,
                'lastAckedSeq' => (int) ($data['last_acked_seq'] ?? 0),
                'minOtherActiveSeq' => $minOther,
            ];
        }

        return $result;
    }

    public function ackDelivery(ConnectionInterface $db, ConsumedDelivery $delivery, ?WorkerLease $workerLease = null): bool
    {
        return $this->settlement->ackDelivery($db, $delivery, $workerLease);
    }

    /** @return array{released: bool, newState: ?string, outOfOrderDeferrals: int, attempts: int} */
    public function releaseDelivery(ConnectionInterface $db, ConsumedDelivery $delivery, ?WorkerLease $workerLease = null): array
    {
        return $this->settlement->releaseDelivery($db, $delivery, $workerLease);
    }

    /** @return array{recorded: bool, newState: ?string, attempts: int} */
    public function failDelivery(
        ConnectionInterface $db, ConsumedDelivery $delivery, Throwable $error, ?WorkerLease $workerLease = null,
    ): array {
        return $this->settlement->failDelivery($db, $delivery, $error, $workerLease);
    }
}
