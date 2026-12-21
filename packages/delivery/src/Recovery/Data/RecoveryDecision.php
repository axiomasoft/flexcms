<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RecoveryDecision
{
    /** @param list<string> $blockingReasons */
    public function __construct(
        public bool $trafficAllowed,
        public string $decision,
        public array $blockingReasons,
        public float $rtoSeconds,
        public float $operatorWaitSeconds,
        public int $rpoWalBytes,
        public string $restoreEpoch,
        public int $lastVerifiedRestrictionPosition,
    ) {}
}
