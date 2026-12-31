<?php

declare(strict_types=1);

namespace FlexCMS\Bundle\Data;

final readonly class BundleJob
{
    /** @param array<string, mixed>|null $report */
    public function __construct(
        public string $jobId,
        public string $installationId,
        public string $siteId,
        public string $direction,
        public ?string $bundleSha256,
        public string $status,
        public ?array $report,
        public string $createdAt,
        public ?string $finishedAt,
    ) {}
}
