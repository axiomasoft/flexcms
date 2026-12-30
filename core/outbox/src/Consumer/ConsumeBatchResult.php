<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

/**
 * Summary counts from a single FencedConsumer::consumeBatch() pass.
 */
final readonly class ConsumeBatchResult
{
    public function __construct(
        public int $claimedCount,
        public int $ackedCount,
        public int $deferredCount,
        public int $failedCount,
        public int $deadLetteredCount,
        public bool $deadlineReached = false,
    ) {}
}
