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
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'ClassicOutboxDispatcher::dispatchBatch() must start outside any open database transaction.'
            );
        }
        if ($consumer === '' || $workerId === '' || $limit < 1 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('consumer, workerId, positive limit, and positive leaseSeconds are required.');
        }

        $reaped = $this->driver->reapExpiredLeases($db, $limit);
        $events = $this->driver->claimNext($db, $workerId, $limit, $leaseSeconds);

        $sent = 0;
        $deduplicated = 0;
        $failed = 0;
        $leaseLost = 0;

        foreach ($events as $event) {
            if ($this->driver->hasReceipt($db, $consumer, $event->eventId)) {
                if ($this->driver->ack($db, $event->eventId, $workerId)) {
                    $deduplicated++;
                } else {
                    $leaseLost++;
                }

                continue;
            }

            // Re-check transaction boundary after receipt lookup before invoking external handler.
            /** @phpstan-ignore if.alwaysFalse */
            if (TransactionState::isOpen($db)) {
                throw new OutboxIoInTransactionException(
                    'ClassicOutboxDispatcher refuses to execute consumer handlers inside an open database transaction.'
                );
            }

            try {
                $handler($event);
            } catch (Throwable $e) {
                $recorded = $this->driver->fail($db, $event->eventId, $workerId, ErrorRedactor::redact($e), attempt: max(1, $event->attempts));
                if ($recorded) {
                    $failed++;
                } else {
                    $leaseLost++;
                }

                continue;
            }

            $acked = $db->transaction(function (ConnectionInterface $tx) use ($consumer, $workerId, $event): bool {
                if (! $this->driver->ack($tx, $event->eventId, $workerId)) {
                    return false;
                }
                $this->driver->recordReceipt($tx, $consumer, $event->eventId);

                return true;
            });

            if ($acked) {
                $sent++;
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
