<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

/**
 * Summary counts from an IntentWorker dispatch or reconciliation cycle.
 */
final readonly class IntentBatchResult
{
    public function __construct(
        public int $expiredToUncertainCount,
        public int $claimedCount,
        public int $completedCount,
        public int $uncertainCount,
        public int $supersededCount,
        public int $expiredStaleCount,
        public int $failedCount,
    ) {}
}
