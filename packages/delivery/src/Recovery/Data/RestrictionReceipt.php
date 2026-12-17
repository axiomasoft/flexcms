<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery\Data;

final readonly class RestrictionReceipt
{
    public function __construct(
        public string $installationId,
        public string $restoreEpoch,
        public string $changeId,
        public ?string $siteId,
        public string $owner,
        public string $objectRef,
        public string $action,
        public int $appliedPosition,
        public string $recordedAt,
        public string $postconditionDigest,
    ) {}
}
