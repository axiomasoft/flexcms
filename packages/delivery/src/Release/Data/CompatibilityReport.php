<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

final readonly class CompatibilityReport
{
    /**
     * @param  array{0: int, 1: int}  $previousReadRange
     * @param  array{0: int, 1: int}  $previousWriteRange
     * @param  array{0: int, 1: int}  $targetReadRange
     * @param  array{0: int, 1: int}  $targetWriteRange
     * @param  array<string, bool>  $checks
     */
    public function __construct(
        public bool $compatible,
        public string $reasonCode,
        public string $previousReleaseId,
        public string $targetReleaseId,
        public int $targetSchemaVersion,
        public array $previousReadRange,
        public array $previousWriteRange,
        public array $targetReadRange,
        public array $targetWriteRange,
        public array $checks,
        public string $schemaPlanDigest,
        public string $previousTreeDigest,
        public string $targetTreeDigest,
        public string $previousManifestDigest,
        public string $targetManifestDigest,
        public int $previousSequence,
        public int $targetSequence,
        public ?string $targetBaseReleaseId = null,
        public ?string $targetBaseManifestDigest = null,
    ) {}
}
