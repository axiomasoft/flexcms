<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RestoredCheckpoint
{
    /** @param array<string, mixed> $seal */
    public function __construct(
        public bool $valid,
        public string $reasonCode,
        public string $installationId,
        public string $releaseId,
        public string $baseReleaseId,
        public string $schemaPlanDigest,
        public string $startLsn,
        public string $secondOrderCommitLsn,
        public string $targetLsn,
        public string $archivedThroughLsn,
        public string $actualRestoredLsn,
        public int $timeline,
        public int $restrictionPosition,
        public string $restrictionDigest,
        public int $entitlementSequence,
        public string $restoreEpochBefore,
        public int $verifiedObjectsCount,
        public bool $controlIndependent,
        public array $seal = [],
    ) {}
}
