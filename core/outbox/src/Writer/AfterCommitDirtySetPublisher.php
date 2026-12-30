<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use Closure;
use FlexCMS\Kernel\Database\IsolationLevel;
use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Outbox\Contracts\DirtySetSignalInterface;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Transactional outbox publisher persisting events inside Tx1 and issuing a non-blocking,
 * 50 ms-budgeted Dirty-Set ZADD NX hint strictly in DB::afterCommit().
 *
 * Guarantees:
 * - Zero Redis/network I/O executes while any DB transaction is open.
 * - Transient Redis outages never throw into the caller's HTTP response.
 */
final class AfterCommitDirtySetPublisher implements EventPublisherInterface
{
    public const int DEFAULT_SIGNAL_BUDGET_MS = 50;

    /** @var WeakMap<object, list<array{accountId: string, occurredAtMs: int}>> */
    private WeakMap $deferredSignals;

    /**
     * @param  (Closure(Throwable): void)|null  $onSignalFailure
     */
    public function __construct(
        private readonly OutboxWriter $writer,
        private readonly DirtySetSignalInterface $signal,
        private readonly int $signalBudgetMs = self::DEFAULT_SIGNAL_BUDGET_MS,
        private readonly ?Closure $onSignalFailure = null,
    ) {
        if ($this->signalBudgetMs < 1 || $this->signalBudgetMs > 1000) {
            throw new InvalidArgumentException('AfterCommitDirtySetPublisher signalBudgetMs must be within [1, 1000].');
        }

        $this->deferredSignals = new WeakMap;
    }

    /**
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
    {
        if ($db->transactionLevel() === 0) {
            /** @var OutboxPublishReceipt $receipt */
            $receipt = $db->transaction(fn (ConnectionInterface $tx): OutboxPublishReceipt => $this->writer->write($tx, $envelope, $consumers));

            $signaled = $this->dispatchSignalSafely($db, $envelope->accountId, $receipt->occurredAtMs);

            return $receipt->withSignaled($signaled);
        }

        $receipt = $this->writer->write($db, $envelope, $consumers);
        $this->scheduleAfterCommit($db, $envelope->accountId, $receipt->occurredAtMs);

        return $receipt;
    }

    /**
     * Executes $fn inside a tenant-aware (or plain) DB transaction and flushes any buffered
     * Dirty-Set signals strictly after the root transaction commits.
     *
     * @template TReturn
     *
     * @param  callable(ConnectionInterface): TReturn  $fn
     * @return TReturn
     */
    public function runInTransaction(
        ConnectionInterface $db,
        callable $fn,
        ?ScopeContext $scope = null,
        ?IsolationLevel $isolation = null,
    ): mixed {
        $watermark = count($this->deferredSignals[$db] ?? []);
        try {
            $result = $scope !== null
                ? TenantSqlTransaction::run($db, $scope, $fn, $isolation)
                : $db->transaction(static fn (ConnectionInterface $tx): mixed => $fn($tx));
        } catch (Throwable $e) {
            if ($watermark === 0) {
                $this->discardDeferredSignals($db);
            } elseif ($this->deferredSignals->offsetExists($db)) {
                $this->deferredSignals[$db] = array_slice($this->deferredSignals[$db], 0, $watermark);
            }
            throw $e;
        }

        if ($db->transactionLevel() === 0) {
            $this->flushDeferredSignals($db);
        }

        return $result;
    }

    /**
     * Flushes signals buffered for connections without an initialized TransactionsManager
     * once the root transaction has committed.
     */
    public function flushDeferredSignals(ConnectionInterface $db): int
    {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'Cannot flush Dirty-Set Redis signals while a database transaction is still open.'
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

    /**
     * @return list<array{accountId: string, occurredAtMs: int}>
     */
    public function pendingSignalsFor(ConnectionInterface $db): array
    {
        return $this->deferredSignals[$db] ?? [];
    }

    private function scheduleAfterCommit(ConnectionInterface $db, string $accountId, int $occurredAtMs): void
    {
        if (method_exists($db, 'afterCommit')) {
            try {
                $db->afterCommit(function () use ($db, $accountId, $occurredAtMs): void {
                    if (TransactionState::isOpen($db)) {
                        // A connection's TransactionsManager bound mid-TX can invoke callbacks immediately;
                        // refuse Redis I/O inside TX and defer until root commit.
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
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException(
                'Refusing Dirty-Set Redis I/O inside an open database transaction.'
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
