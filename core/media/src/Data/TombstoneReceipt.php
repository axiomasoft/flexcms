<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

use DateTimeImmutable;

final readonly class TombstoneReceipt
{
    public function __construct(
        public string $tombstoneId,
        public string $installationId,
        public string $scopeType,
        public string $scopeId,
        public string $fileId,
        public string $reason,
        public string $restoreEpoch,
        public DateTimeImmutable $revokedAt,
        public bool $alreadyRevoked = false,
    ) {}
}
