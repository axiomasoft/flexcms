<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\DirtySet;

/**
 * Outcome returned by a tenant slice processor for FaultIsolatedWorkerLoop fairness accounting.
 */
final readonly class TenantSliceResult
{
    public function __construct(
        public int $processedCount,
        public bool $hasMoreWork,
        public bool $openTransactionLeak = false,
    ) {}
}
