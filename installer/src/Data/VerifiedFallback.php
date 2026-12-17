<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class VerifiedFallback
{
    public function __construct(
        public string $currentLink,
        public string $previousReleaseDir,
        public string $previousReleaseId,
        public string $previousManifestDigest,
        public string $expectedCurrentTarget,
        public string $schemaCompatibilityDigest,
        public bool $writeBarrierVerified,
        public ?string $previousManifestPath = null,
        public ?string $compatibilityProofPath = null,
        public ?string $previousTreeDigest = null,
    ) {}
}
