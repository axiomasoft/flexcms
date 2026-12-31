<?php

declare(strict_types=1);

namespace FlexCMS\Bundle\Data;

final readonly class BundleCursor
{
    public function __construct(
        public string $jobId,
        public string $section,
        public string $cursorKey,
        public string $updatedAt,
    ) {}
}
