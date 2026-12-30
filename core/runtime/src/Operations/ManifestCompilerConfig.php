<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Product-neutral configuration for AOT ManifestCompiler (S17).
 */
final readonly class ManifestCompilerConfig
{
    public function __construct(
        public string $cellId,
        public string $contractsOutputDir,
        public string $phpCachePath,
        public string $headerPrefix = 'Chassis-',
        public string $mcpProtocolVersion = '2026-03-26',
        public BoundarySchemaPolicy $boundaryPolicy = new BoundarySchemaPolicy,
        public string $logicalToolExtensionKey = 'x-logical-tool',
        public string $ed25519KeyId = 'chassis-aot-v1',
        public string $ed25519SigningSeed = 'chassis-aot-manifest-signing-seed-v1',
    ) {
        if (trim($this->cellId) === '') {
            throw new InvalidArgumentException('ManifestCompilerConfig cellId must not be empty.');
        }

        if (trim($this->contractsOutputDir) === '') {
            throw new InvalidArgumentException('ManifestCompilerConfig contractsOutputDir must not be empty.');
        }

        if (trim($this->phpCachePath) === '') {
            throw new InvalidArgumentException('ManifestCompilerConfig phpCachePath must not be empty.');
        }

        if (trim($this->headerPrefix) === '') {
            throw new InvalidArgumentException('ManifestCompilerConfig headerPrefix must not be empty.');
        }

        if (trim($this->mcpProtocolVersion) === '') {
            throw new InvalidArgumentException('ManifestCompilerConfig mcpProtocolVersion must not be empty.');
        }
    }
}
