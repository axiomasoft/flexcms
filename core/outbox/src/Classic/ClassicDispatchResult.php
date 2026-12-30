<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Classic;

/**
 * Summary counts returned by a single ClassicOutboxDispatcher batch pass.
 */
final readonly class ClassicDispatchResult
{
    public function __construct(
        public int $reapedCount,
        public int $claimedCount,
        public int $sentCount,
        public int $deduplicatedCount,
        public int $failedCount,
        public int $leaseLostCount,
    ) {}
}
