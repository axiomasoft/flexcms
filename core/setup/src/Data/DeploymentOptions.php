<?php

declare(strict_types=1);

namespace Flex\Setup\Data;

/** Host policy is immutable. The files it references are reread on every safety check. */
final readonly class DeploymentOptions
{
    /** @param array<string, string> $optionalFeatures */
    public function __construct(
        public string $releaseProfileSha256 = '',
        public ?string $topologyPath = null,
        public ?string $trustRootsPath = null,
        public ?string $writeBarrierFile = null,
        public array $optionalFeatures = [],
    ) {}

    public function trustRootsFile(): ?string
    {
        $anchor = $this->topologyPath ?? $this->writeBarrierFile;

        return $this->trustRootsPath ?? ($anchor === null ? null : dirname($anchor).'/trust-roots.json');
    }
}
