<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RestoreEvidence
{
    public function __construct(
        public string $actualRestoredLsn,
        public int $actualTimeline,
        public bool $walContinuous,
        public string $appClusterSystemId,
        public string $controlClusterSystemId,
        public string $actualSchemaPlanDigest,
        public int $actualEntitlementSequence,
        public int $restoredRestrictionPosition,
        public string $restoredRestrictionDigest,
        public string $restoreEpochBefore,
        public ?string $walGapSegment = null,
    ) {}
}
