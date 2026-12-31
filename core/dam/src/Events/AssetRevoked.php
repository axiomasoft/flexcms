<?php

declare(strict_types=1);

namespace Flex\Dam\Events;

use DateTimeImmutable;

final readonly class AssetRevoked
{
    public function __construct(
        public string $installationId,
        public string $scopeType,
        public string $scopeId,
        public string $fileId,
        public string $shortId,
        public string $reason,
        public string $restoreEpoch,
        public DateTimeImmutable $revokedAt,
    ) {}
}
