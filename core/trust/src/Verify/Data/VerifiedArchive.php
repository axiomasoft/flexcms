<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Verify\Data;

final readonly class VerifiedArchive
{
    public function __construct(
        public string $archivePath,
        public int $size,
        public string $sha256,
        public string $releaseId,
        public int $entryCount,
    ) {}
}
