<?php

declare(strict_types=1);

namespace Flex\Outbox\DirtySet;

/**
 * Telemetry summary from one ReconciliationSweeper::sweepOnce() pass.
 */
final readonly class SweepReport
{
    /**
     * @param  list<string>  $requeuedAccountIds
     * @param  array<string, string>  $failedAccounts
     */
    public function __construct(
        public int $scannedAccounts,
        public int $requeuedAccounts,
        public int $staleEventsFound,
        public array $requeuedAccountIds = [],
        public array $failedAccounts = [],
    ) {}
}
