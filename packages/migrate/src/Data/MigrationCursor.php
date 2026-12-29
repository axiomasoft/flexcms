<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Data;

final readonly class MigrationCursor
{
    public function __construct(
        public string $jobId,
        public string $entityKind,
        public string $externalId,
        public string $localId,
        public string $payloadHash,
        public string $migratedAt,
    ) {}
}
