<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Transport;

use FlexCMS\Kernel\Database\TransactionState;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Outbox\Consumer\ConsumerDiagnostics;
use FlexCMS\Outbox\Contracts\DirtySetSignalInterface;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use FlexCMS\Outbox\Writer\OutboxIoInTransactionException;
use FlexCMS\Outbox\Writer\OutboxWriter;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Trigger-gated zero-rewire seam between Postgres+Redis Dirty-Set and 64-shard NATS JetStream.
 * Remains passive until sustained throughput (> 200-500 eps) or lag triggers per-account activation.
 */
final class NatsJetStreamTriggerSeam implements DirtySetSignalInterface, EventPublisherInterface
{
    public const int DEFAULT_EPS_THRESHOLD = 200;

    public const int DEFAULT_OLDEST_PENDING_AGE_MS_THRESHOLD = 1000;

    /** @var array<string, bool> */
    private array $activatedAccounts = [];

    /** @var WeakMap<object, list<NatsRoutedMessage>> */
    private WeakMap $deferredMessages;

    public function __construct(
        private readonly EventPublisherInterface $primaryPublisher,
        private readonly DirtySetSignalInterface $primarySignal,
        private readonly OutboxWriter $writer,
        private readonly Nats64ShardSubjectRouter $router,
        private readonly ?NatsPublishBridgeInterface $bridge = null,
        private readonly int $epsThreshold = self::DEFAULT_EPS_THRESHOLD,
        private readonly int $oldestPendingAgeMsThreshold = self::DEFAULT_OLDEST_PENDING_AGE_MS_THRESHOLD,
        private readonly int $signalBudgetMs = 50,
    ) {
        if ($this->epsThreshold < 1 || $this->oldestPendingAgeMsThreshold < 1 || $this->signalBudgetMs < 1) {
            throw new InvalidArgumentException('NatsJetStreamTriggerSeam thresholds and budget must be positive.');
        }

        $this->deferredMessages = new WeakMap;
    }

    public function shouldActivate(ConsumerDiagnostics $diagnostics, int $sustainedEps): bool
    {
        return $sustainedEps > $this->epsThreshold
            || $diagnostics->oldestPendingAgeMs > $this->oldestPendingAgeMsThreshold;
    }

    public function activateForAccount(string $accountId): void
    {
        $this->activatedAccounts[$accountId] = true;
    }

    public function deactivateForAccount(string $accountId): void
    {
        unset($this->activatedAccounts[$accountId]);
    }

    public function isActivatedForAccount(string $accountId): bool
    {
        return $this->activatedAccounts[$accountId] ?? false;
    }

    /**
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
    {
        if (! $this->isActivatedForAccount($envelope->accountId) || $this->bridge === null) {
            return $this->primaryPublisher->publish($db, $envelope, $consumers);
        }

        if ($db->transactionLevel() === 0) {
            /** @var OutboxPublishReceipt $receipt */
            $receipt = $db->transaction(
                fn (ConnectionInterface $tx): OutboxPublishReceipt => $this->writer->write($tx, $envelope, $consumers),
            );
            $routed = $this->router->route($envelope, $receipt->occurredAtMs);
            $signaled = $this->dispatchNatsSafely($db, $routed);

            return $receipt->withSignaled($signaled);
        }

        $receipt = $this->writer->write($db, $envelope, $consumers);
        $routed = $this->router->route($envelope, $receipt->occurredAtMs);
        $this->scheduleNatsAfterCommit($db, $routed);

        return $receipt;
    }

    public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
    {
        if (! $this->isActivatedForAccount($accountId) || $this->bridge === null) {
            return $this->primarySignal->signal($accountId, $occurredAtMs, $budgetMs);
        }

        try {
            $routed = $this->router->routeTriggerSignal($accountId, $occurredAtMs);
            if ($this->bridge->publish($routed, $budgetMs)) {
                return true;
            }
        } catch (Throwable) {
            // Fall back to Redis Dirty-Set hint so durability/wakeups stay intact.
        }

        return $this->primarySignal->signal($accountId, $occurredAtMs, $budgetMs);
    }

    public function flushDeferredMessages(ConnectionInterface $db): int
    {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('Cannot dispatch NATS messages inside an open database transaction.');
        }

        $messages = $this->deferredMessages[$db] ?? [];
        unset($this->deferredMessages[$db]);

        $sent = 0;
        foreach ($messages as $message) {
            if ($this->dispatchNatsSafely($db, $message)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function discardDeferredMessages(ConnectionInterface $db): void
    {
        unset($this->deferredMessages[$db]);
    }

    private function scheduleNatsAfterCommit(ConnectionInterface $db, NatsRoutedMessage $message): void
    {
        if (method_exists($db, 'afterCommit')) {
            try {
                $db->afterCommit(function () use ($db, $message): void {
                    if (TransactionState::isOpen($db)) {
                        $this->bufferMessage($db, $message);

                        return;
                    }

                    $this->dispatchNatsSafely($db, $message);
                });

                return;
            } catch (RuntimeException) {
                // Connection has no TransactionsManager; buffer until root commit flush.
            }
        }

        $this->bufferMessage($db, $message);
    }

    private function bufferMessage(ConnectionInterface $db, NatsRoutedMessage $message): void
    {
        $list = $this->deferredMessages[$db] ?? [];
        $list[] = $message;
        $this->deferredMessages[$db] = $list;
    }

    private function dispatchNatsSafely(ConnectionInterface $db, NatsRoutedMessage $message): bool
    {
        if (TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('Refusing NATS I/O inside an open database transaction.');
        }

        try {
            if ($this->bridge !== null && $this->bridge->publish($message, $this->signalBudgetMs)) {
                return true;
            }
        } catch (Throwable) {
            // Fall back to Dirty-Set below.
        }

        try {
            return $this->primarySignal->signal($message->accountId, $message->occurredAtMs, $this->signalBudgetMs);
        } catch (Throwable) {
            return false;
        }
    }
}
