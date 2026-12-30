<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

final readonly class EntitlementCheckRequest
{
    public ?int $readStaleWindowSeconds;

    public ?int $readStaleWindow;

    public function __construct(
        public string $accountId,
        public ?string $featureKey = null,
        public ?string $quotaKey = null,
        public bool $write = false,
        public ?int $minimumPolicyEpoch = null,
        ?int $readStaleWindowSeconds = null,
        public bool $requiresUserSeat = false,
        public ?string $appSlotKey = null,
        public ?string $actorId = null,
        ?int $readStaleWindow = null,
    ) {
        $resolvedWindow = $readStaleWindowSeconds ?? $readStaleWindow;
        $this->readStaleWindowSeconds = $resolvedWindow;
        $this->readStaleWindow = $resolvedWindow;
    }
}
