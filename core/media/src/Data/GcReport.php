<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

final readonly class GcReport
{
    /**
     * @param  list<string>  $blockedFileIds
     * @param  list<string>  $releasedFileIds
     */
    public function __construct(
        public int $scanned,
        public array $blockedFileIds,
        public array $releasedFileIds,
        public int $tombstonedBlobs,
        public int $sweptBlobs,
        public bool $dryRun,
    ) {}
}
