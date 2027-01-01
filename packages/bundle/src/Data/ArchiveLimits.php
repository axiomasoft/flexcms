<?php

declare(strict_types=1);

namespace Flex\Bundle\Data;

final readonly class ArchiveLimits
{
    public function __construct(
        public int $maxUnpackedBytes = 268_435_456,
        public int $maxBlobBytes = 67_108_864,
        public int $maxSectionBytes = 33_554_432,
    ) {}
}
