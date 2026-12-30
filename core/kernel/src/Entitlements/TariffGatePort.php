<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

use Closure;
use RuntimeException;

interface TariffGatePort
{
    /**
     * @template T
     *
     * @param  Closure(self): T  $work
     * @return T
     */
    public function withinRequest(Closure $work): mixed;

    public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool;

    /**
     * @throws RuntimeException When policy cannot be verified or the feature is disabled.
     */
    public function requireFeature(
        string $accountId,
        string $featureKey,
        bool $write = false,
        int $minimumEpoch = 1,
    ): EntitlementDecision;

    /**
     * Returns an exact decimal string, or null for unlimited. Local entity caps can use the stale read window.
     */
    public function limitFor(
        string $accountId,
        string $quotaKey,
        bool $write = false,
        int $minimumEpoch = 1,
        bool $localEntityCap = false,
    ): ?string;
}
