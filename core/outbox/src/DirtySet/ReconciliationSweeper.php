<?php

declare(strict_types=1);

namespace Flex\Outbox\DirtySet;

use Closure;
use Flex\Kernel\Database\TransactionState;
use Flex\Outbox\Consumer\WorkerLease;
use Flex\Outbox\Consumer\WorkerLeaseManager;
use Flex\Outbox\Contracts\DirtySetSignalInterface;
use Flex\Outbox\Support\ErrorRedactor;
use Flex\Outbox\Writer\OutboxIoInTransactionException;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Low-frequency reconciliation sweeper (300 s cadence) scanning active tenant DBs for unpublished
 * outbox rows (`published_at IS NULL AND created_at < clock_timestamp() - interval '30 seconds'`)
 * and re-seeding the Redis Dirty-Set ZSET.
 */
final readonly class ReconciliationSweeper
{
    public const int DEFAULT_CADENCE_SECONDS = 300;

    public const int DEFAULT_STALE_AFTER_SECONDS = 30;

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    /**
     * @param  Closure(): iterable<ActiveAccountTarget>  $activeAccountsProvider
     */
    public function __construct(
        private DirtySetSignalInterface $signal,
        private Closure $activeAccountsProvider,
        private string $schema = 'integration',
        private int $staleAfterSeconds = self::DEFAULT_STALE_AFTER_SECONDS,
        private int $limitPerAccount = 100,
        private int $signalBudgetMs = 50,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid sweeper schema "%s".', $this->schema));
        }

        if ($this->staleAfterSeconds < 0 || $this->limitPerAccount < 1 || $this->signalBudgetMs < 1) {
            throw new InvalidArgumentException('ReconciliationSweeper parameters must be valid non-negative/positive integers.');
        }
    }

    /**
     * Runs a single sweep optionally fenced by a cluster-wide table lease (`worker_leases`).
     */
    public function sweepOnce(
        ?ConnectionInterface $leaseDb = null,
        ?WorkerLeaseManager $leaseManager = null,
        string $leaseKey = 'outbox:reconciliation_sweeper',
        ?string $holderId = null,
        int $leaseTtlSeconds = 60,
    ): SweepReport {
        self::assertOutsideTransaction($leaseDb);
        $effectiveHolder = ($holderId !== null && $holderId !== '')
            ? $holderId
            : 'sweeper-'.bin2hex(random_bytes(8));
        $lease = null;
        if ($leaseDb !== null && $leaseManager !== null) {
            $lease = $leaseManager->acquire($leaseDb, $leaseKey, $effectiveHolder, $leaseTtlSeconds);
            if ($lease === null) {
                return new SweepReport(0, 0, 0);
            }
        }

        try {
            return $this->executeSweep($leaseDb, $leaseManager, $lease);
        } finally {
            if ($lease !== null && ! TransactionState::isOpen($leaseDb)) {
                try {
                    $leaseManager->release($leaseDb, $lease);
                } catch (Throwable) {
                    // Lease expires naturally on TTL via clock_timestamp().
                }
            }
        }
    }

    private function executeSweep(
        ?ConnectionInterface $leaseDb,
        ?WorkerLeaseManager $leaseManager,
        ?WorkerLease $lease,
    ): SweepReport {
        $qSchema = '"'.$this->schema.'"';
        $scanned = 0;
        $requeued = 0;
        $staleEventsFound = 0;
        $requeuedAccounts = [];
        $failedAccounts = [];

        foreach (($this->activeAccountsProvider)() as $target) {
            self::assertOutsideTransaction($leaseDb);
            if ($lease !== null && $leaseDb !== null && $leaseManager !== null && ! $leaseManager->isFenceValid($leaseDb, $lease)) {
                break;
            }

            $scanned++;
            try {
                $db = $target->connection();
                self::assertOutsideTransaction($db);
                /** @var list<mixed> $rows */
                $rows = $db->select(
                    "SELECT event_id, occurred_at_ms
                       FROM {$qSchema}.sweep_unpublished_events_v1(CAST(? AS integer), CAST(? AS integer))",
                    [$this->staleAfterSeconds, $this->limitPerAccount],
                    false,
                );

                if ($rows === []) {
                    continue;
                }

                $staleEventsFound += count($rows);
                $oldestMs = null;
                foreach ($rows as $row) {
                    $msVal = is_array($row) ? ($row['occurred_at_ms'] ?? null) : ($row instanceof stdClass ? ($row->occurred_at_ms ?? null) : null);
                    if (is_numeric($msVal)) {
                        $msInt = (int) $msVal;
                        if ($oldestMs === null || $msInt < $oldestMs) {
                            $oldestMs = $msInt;
                        }
                    }
                }

                self::assertOutsideTransaction($db);
                self::assertOutsideTransaction($leaseDb);
                if ($oldestMs !== null && $this->signal->signal($target->accountId, $oldestMs, $this->signalBudgetMs)) {
                    $requeued++;
                    $requeuedAccounts[] = $target->accountId;
                }
            } catch (OutboxIoInTransactionException $e) {
                throw $e;
            } catch (Throwable $e) {
                $failedAccounts[$target->accountId] = ErrorRedactor::redact($e);
            }
        }

        return new SweepReport(
            scannedAccounts: $scanned,
            requeuedAccounts: $requeued,
            staleEventsFound: $staleEventsFound,
            requeuedAccountIds: $requeuedAccounts,
            failedAccounts: $failedAccounts,
        );
    }

    private static function assertOutsideTransaction(?ConnectionInterface $db): void
    {
        if ($db !== null && TransactionState::isOpen($db)) {
            throw new OutboxIoInTransactionException('ReconciliationSweeper must run outside any open transaction.');
        }
    }
}
