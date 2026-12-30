<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use Closure;
use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Outbox\Contracts\DirtySetSignalInterface;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Partitioned-PG EventPublisherInterface driver wrapping OutboxWriter.
 *
 * Requires an active caller transaction (transactionLevel() >= 1) and schedules optional
 * Dirty-Set wakeup hints strictly outside open database transactions.
 */
final class PartitionedPgOutboxDriver implements EventPublisherInterface
{
    public const int DEFAULT_SIGNAL_BUDGET_MS = AfterCommitDirtySetPublisher::DEFAULT_SIGNAL_BUDGET_MS;

    /** @var WeakMap<object, list<array{accountId: string, occurredAtMs: int}>> */
    private WeakMap $deferredSignals;

    /**
     * @param  (Closure(Throwable): void)|null  $onSignalFailure
     */
    public function __construct(
        private readonly OutboxWriter $writer,
        private readonly ?DirtySetSignalInterface $signal = null,
        private readonly int $signalBudgetMs = self::DEFAULT_SIGNAL_BUDGET_MS,
        private readonly ?Closure $onSignalFailure = null,
    ) {
        if ($this->signalBudgetMs < 1 || $this->signalBudgetMs > 1000) {
            throw new InvalidArgumentException('PartitionedPgOutboxDriver signalBudgetMs must be within [1, 1000].');
        }

        $this->deferredSignals = new WeakMap;
    }

    /**
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
    {
        if ($db->transactionLevel() <= 0) {
            throw new OutboxTransactionRequiredException(
                'PartitionedPgOutboxDriver::publish() must execute inside an active database transaction.'
            );
        }

        $receipt = $this->writer->write($db, $envelope, $consumers);
        if ($this->signal !== null) {
            $this->scheduleAfterCommit($db, $envelope->accountId, $receipt->occurredAtMs);
        }

        return $receipt;
    }

    public function flushDeferredSignals(ConnectionInterface $db): int
    {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'Cannot flush Dirty-Set wakeup hints while a database transaction is still open.'
            );
        }

        $queued = $this->deferredSignals[$db] ?? [];
        unset($this->deferredSignals[$db]);

        $sent = 0;
        foreach ($queued as $item) {
            if ($this->dispatchSignalSafely($db, $item['accountId'], $item['occurredAtMs'])) {
                $sent++;
            }
        }

        return $sent;
    }

    public function discardDeferredSignals(ConnectionInterface $db): void
    {
        unset($this->deferredSignals[$db]);
    }

    private function scheduleAfterCommit(ConnectionInterface $db, string $accountId, int $occurredAtMs): void
    {
        if (method_exists($db, 'afterCommit')) {
            try {
                $db->afterCommit(function () use ($db, $accountId, $occurredAtMs): void {
                    if (TransactionState::isOpen($db)) {
                        $this->bufferSignal($db, $accountId, $occurredAtMs);

                        return;
                    }

                    $this->dispatchSignalSafely($db, $accountId, $occurredAtMs);
                });

                return;
            } catch (RuntimeException) {
                // Connection has no TransactionsManager configured; buffer for explicit post-commit flush.
            }
        }

        $this->bufferSignal($db, $accountId, $occurredAtMs);
    }

    private function bufferSignal(ConnectionInterface $db, string $accountId, int $occurredAtMs): void
    {
        $list = $this->deferredSignals[$db] ?? [];
        $list[] = ['accountId' => $accountId, 'occurredAtMs' => $occurredAtMs];
        $this->deferredSignals[$db] = $list;
    }

    private function dispatchSignalSafely(ConnectionInterface $db, string $accountId, int $occurredAtMs): bool
    {
        if ($this->signal === null) {
            return false;
        }
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'Refusing Dirty-Set wakeup hint I/O inside an open database transaction.'
            );
        }

        try {
            return $this->signal->signal($accountId, $occurredAtMs, $this->signalBudgetMs);
        } catch (Throwable $e) {
            if ($this->onSignalFailure !== null) {
                ($this->onSignalFailure)($e);
            }

            return false;
        }
    }
}
