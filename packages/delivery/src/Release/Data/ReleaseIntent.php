<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

use DateTimeImmutable;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

final readonly class ReleaseIntent
{
    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $platform
     * @param  list<string>  $requiredCompatibilityChecks
     */
    public function __construct(
        public string $installationId,
        public string $operationId,
        public string $product,
        public string $profile,
        public string $previousReleaseId,
        public string $previousManifestPath,
        public ?string $previousBaseManifestPath,
        public string $previousTreeDir,
        public string $targetReleaseId,
        public string $targetManifestPath,
        public ?string $targetBaseManifestPath,
        public string $targetTreeDir,
        public string $schemaPlanDigest,
        public int $targetSchemaVersion,
        public string $currentLink,
        public string $lockDir,
        public string $journalDir,
        public string $barrierFile,
        public string $fallbackDir,
        public TrustRoots $trustRoots,
        public array $platform,
        public DateTimeImmutable $now,
        public array $requiredCompatibilityChecks = [
            'read_n_minus_1',
            'write_n_minus_1',
            'stored_outcome',
            'asset_versions',
            'inbox_compatibility',
        ],
    ) {}
}
