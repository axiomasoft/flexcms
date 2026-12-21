<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class InstallationMarkerData
{
    public function __construct(
        public string $installationId,
        public string $deploymentId,
        public string $accountId,
        public string $bindingId,
        public int $bindingGeneration,
        public string $accountIncarnation,
        public string $restoreEpoch,
        public string $profile = 'store',
        public string $stage = 'ready',
        public int $restrictionPosition = 0,
        public ?string $restrictionDigest = null,
    ) {}
}
