<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

use Closure;
use FlexCMS\Outbox\Consumer\WorkerLeaseLostException;
use InvalidArgumentException;
use Throwable;

/**
 * Fault-isolated tenant outbox worker loop enforcing:
 * - Strict fairness slice budgets: MAX_BATCH = 50, MAX_SLICE_MS = 1500 (tail requeued to back).
 * - Immediate tenant quarantine (Equal Jitter up to 300 s) + exit(75) EX_TEMPFAIL respawn on
 *   DB failure, open-TX leak, or RuntimePoisonedException.
 */
final class FaultIsolatedWorkerLoop
{
    public const int MAX_BATCH = 50;

    public const int MAX_SLICE_MS = 1500;

    public const int EX_TEMPFAIL = TenantQuarantinePolicy::EXIT_TEMPFAIL;

    private int $nextShardCursor = 0;

    /** @var Closure(int): void */
    private readonly Closure $exitHandler;

    /**
     * @param  (Closure(int): void)|null  $exitHandler
     * @param  (Closure(DirtySetClaim, Throwable): void)|null  $onSettlementError
     */
    public function __construct(
        private readonly RedisDirtySetCoordinator $coordinator,
        private readonly TenantQuarantinePolicy $quarantine,
        private readonly int $maxBatch = self::MAX_BATCH,
        private readonly int $maxSliceMs = self::MAX_SLICE_MS,
        private readonly int $tailDelayMs = RedisDirtySetCoordinator::DEFAULT_TAIL_DELAY_MS,
        ?Closure $exitHandler = null,
        private readonly ?Closure $onSettlementError = null,
    ) {
        if ($this->maxBatch < 1 || $this->maxSliceMs < 1 || $this->tailDelayMs < 0) {
            throw new InvalidArgumentException('FaultIsolatedWorkerLoop budgets must be positive.');
        }

        $this->exitHandler = $exitHandler ?? static function (int $code): never {
            exit($code);
        };
    }

    /**
     * Executes one fair tenant slice.
     *
     * @param  Closure(string, int, int): TenantSliceResult  $processAccount  Receives the account, batch limit, and absolute hrtime() deadline in nanoseconds.
     */
    public function runOnce(Closure $processAccount, ?int $nowMs = null): WorkerStepResult
    {
        try {
            $claim = $this->coordinator->claimAcrossShards($this->nextShardCursor, $nowMs);
        } catch (Throwable) {
            ($this->exitHandler)(self::EX_TEMPFAIL);

            return WorkerStepResult::infrastructureFailure(null, self::EX_TEMPFAIL);
        }
        if ($claim === null) {
            return WorkerStepResult::idle();
        }

        $this->nextShardCursor = ($claim->shard + 1) % $this->coordinator->shardCount();

        $deadlineNs = (int) hrtime(true) + $this->maxSliceMs * 1_000_000;
        try {
            $slice = $processAccount($claim->accountId, $this->maxBatch, $deadlineNs);
            if ($slice->openTransactionLeak) {
                throw new RuntimePoisonedException(sprintf(
                    'Tenant "%s" leaked an open database transaction across worker slice exit.',
                    $claim->accountId,
                ));
            }
        } catch (Throwable) {
            try {
                $quarantinedUntil = $this->quarantine->quarantine($claim, $nowMs);
            } catch (Throwable) {
                // If Redis is down, the inflight entry is recovered on lease expiry.
                $quarantinedUntil = null;
            }
            ($this->exitHandler)(self::EX_TEMPFAIL);

            return $quarantinedUntil === null
                ? WorkerStepResult::infrastructureFailure($claim->accountId, self::EX_TEMPFAIL)
                : WorkerStepResult::quarantined($claim->accountId, self::EX_TEMPFAIL);
        }

        $needsRequeue = $slice->hasMoreWork || $slice->processedCount >= $this->maxBatch || hrtime(true) >= $deadlineNs;

        try {
            $settled = $needsRequeue
                ? $this->coordinator->requeueTail($claim, $this->tailDelayMs, $nowMs) !== null
                : $this->coordinator->complete($claim, $nowMs);
            if (! $settled) {
                throw new WorkerLeaseLostException('The dirty-set claim expired or belongs to another worker.');
            }

            return WorkerStepResult::processed($claim->accountId, $slice->processedCount, $needsRequeue);
        } catch (Throwable $redisError) {
            // Tenant DB work succeeded — DO NOT quarantine the healthy tenant!
            // Inflight lease expires naturally after inflightTtlMs (30s) and sweeper guarantees recovery.
            try {
                if ($this->onSettlementError !== null) {
                    ($this->onSettlementError)($claim, $redisError);
                }
            } finally {
                ($this->exitHandler)(self::EX_TEMPFAIL);
            }

            return WorkerStepResult::settlementFailure($claim->accountId, $slice->processedCount, false, self::EX_TEMPFAIL);
        }
    }

    /**
     * Executes up to $maxSlices slices, stopping on idle or a worker exit.
     *
     * @param  Closure(string, int, int): TenantSliceResult  $processAccount  Receives the account, batch limit, and absolute hrtime() deadline in nanoseconds.
     * @return list<WorkerStepResult>
     */
    public function runSlices(Closure $processAccount, int $maxSlices, ?int $nowMs = null): array
    {
        $results = [];
        for ($i = 0; $i < $maxSlices; $i++) {
            $step = $this->runOnce($processAccount, $nowMs);
            $results[] = $step;
            if ($step->idle || $step->exitCode !== null) {
                break;
            }
        }

        return $results;
    }
}
