<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RecordedRestriction
{
    public function __construct(
        public string $installationId,
        public int $position,
        public int $previous,
        public string $previousDigest,
        public string $stage,
        public string $restoreEpoch,
        public string $changeId,
        public ?string $siteId,
        public string $owner,
        public string $objectRef,
        public string $action,
        public string $recordedAt,
        public string $rawBytes,
        public string $digest,
        public string $mac,
    ) {}
}
