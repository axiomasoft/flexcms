<?php

declare(strict_types=1);

namespace Flex\Outbox\Classic;

use Closure;
use Flex\Kernel\Database\TransactionState;
use Flex\Outbox\Support\ErrorRedactor;
use Flex\Outbox\Writer\OutboxIoInTransactionException;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Throwable;

/**
 * Classic-mode outbox dispatcher treating `afterCommit` pushes strictly as wakeup hints
 * and relying on conditional DB claims (`FOR UPDATE SKIP LOCKED`) + `sys_outbox_receipts`
 * deduplication as the single source of truth.
 */
final readonly class ClassicOutboxDispatcher
{
    public function __construct(
        private ClassicOutboxDriver $driver,
    ) {}

    /**
     * Reaps expired leases, claims head-of-stream events, resolves all subscribed consumers
     * for each event, runs only consumers without an existing receipt outside any DB transaction,
     * records one receipt per successful consumer, and acknowledges the event ONLY when all
     * subscribed consumers have receipts (or immediately when 0 consumers subscribe).
     *
     * @param  Closure(ClassicOutboxEvent): array<string, Closure(ClassicOutboxEvent): void>  $resolveConsumers
     */
    public function dispatch(
        ConnectionInterface $db,
        string $workerId,
        Closure $resolveConsumers,
        int $limit = 50,
        int $leaseSeconds = ClassicOutboxDriver::DEFAULT_LEASE_SECONDS,
        ?int $backoffSeconds = null,
    ): ClassicDispatchResult {
        self::assertOutsideTransaction($db, 'ClassicOutboxDispatcher::dispatch() must start outside any open database transaction.');
        if ($workerId === '' || $limit < 1 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('workerId, positive limit, and positive leaseSeconds are required.');
        }

        $reaped = $this->driver->reapExpiredLeases($db, $limit);
        $events = $this->driver->claimNext($db, $workerId, $limit, $leaseSeconds);

        $sent = 0;
        $deduplicated = 0;
        $failed = 0;
        $leaseLost = 0;

        foreach ($events as $event) {
            try {
                $consumers = $resolveConsumers($event);
            } catch (Throwable $e) {
                $recorded = $this->driver->fail(
                    $db,
                    $event->eventId,
                    $workerId,
                    ErrorRedactor::redact($e),
                    backoffSeconds: $backoffSeconds,
                    attempt: max(1, $event->attempts),
                );
                if ($recorded) {
                    $failed++;
                } else {
                    $leaseLost++;
                }

                continue;
            }
            if ($consumers === []) {
                if ($this->driver->ack($db, $event->eventId, $workerId)) {
                    $sent++;
                } else {
                    $leaseLost++;
                }

                continue;
            }

            $allAlreadyHadReceipt = true;
            $firstError = null;

            foreach ($consumers as $consumerName => $handler) {
                if ($consumerName === '') {
                    throw new InvalidArgumentException('Consumer identifier cannot be empty.');
                }

                if ($this->driver->hasReceipt($db, $consumerName, $event->eventId)) {
                    continue;
                }

                $allAlreadyHadReceipt = false;
                self::assertOutsideTransaction(
                    $db,
                    'ClassicOutboxDispatcher refuses to execute consumer handlers inside an open database transaction.',
                );

                try {
                    $handler($event);
                    $this->driver->recordReceipt($db, $consumerName, $event->eventId);
                } catch (Throwable $e) {
                    $firstError ??= $e;
                }
            }

            if ($firstError instanceof Throwable) {
                $recorded = $this->driver->fail(
                    $db,
                    $event->eventId,
                    $workerId,
                    ErrorRedactor::redact($firstError),
                    backoffSeconds: $backoffSeconds,
                    attempt: max(1, $event->attempts),
                );
                if ($recorded) {
                    $failed++;
                } else {
                    $leaseLost++;
                }

                continue;
            }

            if ($this->driver->ack($db, $event->eventId, $workerId)) {
                if ($allAlreadyHadReceipt) {
                    $deduplicated++;
                } else {
                    $sent++;
                }
            } else {
                $leaseLost++;
            }
        }

        return new ClassicDispatchResult(
            reapedCount: $reaped,
            claimedCount: count($events),
            sentCount: $sent,
            deduplicatedCount: $deduplicated,
            failedCount: $failed,
            leaseLostCount: $leaseLost,
        );
    }

    /**
     * Reaps expired leases, claims head-of-stream events, runs the handler outside any DB
     * transaction, and records deduplication receipts atomically with ack.
     *
     * @param  Closure(ClassicOutboxEvent): void  $handler
     */
    public function dispatchBatch(
        ConnectionInterface $db,
        string $consumer,
        string $workerId,
        Closure $handler,
        int $limit = 50,
        int $leaseSeconds = ClassicOutboxDriver::DEFAULT_LEASE_SECONDS,
    ): ClassicDispatchResult {
        if ($consumer === '') {
            throw new InvalidArgumentException('consumer, workerId, positive limit, and positive leaseSeconds are required.');
        }

        return $this->dispatch(
            db: $db,
            workerId: $workerId,
            resolveConsumers: static fn (): array => [$consumer => $handler],
            limit: $limit,
            leaseSeconds: $leaseSeconds,
        );
    }

    private static function assertOutsideTransaction(ConnectionInterface $db, string $message): void
    {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException($message);
        }
    }

    /**
     * Handles an `afterCommit` wakeup hint strictly by triggering a conditional DB claim pass.
     *
     * @param  Closure(ClassicOutboxEvent): void  $handler
     */
    public function handleWakeupHint(
        ConnectionInterface $db,
        string $consumer,
        string $workerId,
        Closure $handler,
        int $limit = 50,
        int $leaseSeconds = ClassicOutboxDriver::DEFAULT_LEASE_SECONDS,
    ): ClassicDispatchResult {
        return $this->dispatchBatch($db, $consumer, $workerId, $handler, $limit, $leaseSeconds);
    }
}
