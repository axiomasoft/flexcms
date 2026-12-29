<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Data;

final readonly class ImportReport
{
    /**
     * @param  array<string, int>  $counts
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $jobId,
        public string $sourceKind,
        public bool $resumed,
        public array $counts,
        public int $skippedByCursor = 0,
        public array $warnings = [],
    ) {}
}
