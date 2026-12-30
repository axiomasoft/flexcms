<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Gc;

use FlexCMS\Dam\Contracts\AssetUsageProvider;
use FlexCMS\Dam\Contracts\DeletionBlocker;
use FlexCMS\Foundation\Context\ExecutionContext;

final readonly class CompositeDeletionBlocker implements DeletionBlocker
{
    /**
     * @param  iterable<AssetUsageProvider>  $usageProviders
     * @param  iterable<DeletionBlocker>  $blockers
     */
    public function __construct(
        private iterable $usageProviders = [],
        private iterable $blockers = [],
    ) {}

    /** @return list<string> */
    public function blockingReasons(ExecutionContext $ctx, string $fileId): array
    {
        $reasons = [];

        foreach ($this->usageProviders as $provider) {
            foreach ($provider->usagesOf($ctx, $fileId) as $usage) {
                $label = trim($usage->reason) !== ''
                    ? $usage->reason
                    : sprintf('%s:%s:%s', $usage->ownerKind, $usage->ownerId, $usage->slotKey);
                $reasons[] = $label;
            }
        }

        foreach ($this->blockers as $blocker) {
            if ($blocker === $this) {
                continue;
            }
            foreach ($blocker->blockingReasons($ctx, $fileId) as $reason) {
                if ($reason !== '') {
                    $reasons[] = $reason;
                }
            }
        }

        return array_values(array_unique($reasons));
    }
}
