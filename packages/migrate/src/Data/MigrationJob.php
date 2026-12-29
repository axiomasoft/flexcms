<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Data;

final readonly class MigrationJob
{
    /** @param array<string, mixed> $stats */
    public function __construct(
        public string $id,
        public string $installationId,
        public string $siteId,
        public string $sourceKind,
        public string $direction,
        public string $status,
        public ?string $bundleDigest,
        public array $stats,
        public ?string $errorCode,
        public string $startedBy,
        public string $createdAt,
        public ?string $finishedAt,
    ) {}
}
