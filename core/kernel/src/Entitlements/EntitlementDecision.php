<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

final readonly class EntitlementDecision
{
    public function __construct(
        public int $policyEpoch,
        public bool $stale = false,
        public ?int $seatOrdinal = null,
        public bool $allowed = true,
        public ?string $limit = null,
        public ?string $reasonCode = null,
    ) {}
}
