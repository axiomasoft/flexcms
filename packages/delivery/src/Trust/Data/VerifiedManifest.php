<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use DateTimeImmutable;

final readonly class VerifiedManifest
{
    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $platform
     * @param  array{0: int, 1: int}  $readRange
     * @param  array{0: int, 1: int}  $writeRange
     */
    public function __construct(
        public string $format,
        public string $issuer,
        public string $kid,
        public string $product,
        public string $profile,
        public string $releaseId,
        public ?string $baseReleaseId,
        public ?string $baseManifestDigest,
        public int $sequence,
        public string $sourceCommit,
        public string $packageSetDigest,
        public string $composerLockDigest,
        public string $pnpmLockDigest,
        public string $assetsDigest,
        public string $registryDigest,
        public string $schemaPlanDigest,
        public array $platform,
        public array $readRange,
        public array $writeRange,
        public string $artifactDigest,
        public int $size,
        public int $expandedSize,
        public DateTimeImmutable $expiresAt,
        public string $envelopeDigest,
        public bool $isStudio,
        public ?VerifiedManifest $baseManifest = null,
    ) {}
}
