<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use FlexCMS\Kernel\Json\JcsDigest;
use InvalidArgumentException;

/**
 * Immutable byte-deterministic output produced by AOT ManifestCompiler.
 */
final readonly class ManifestCompilationResult
{
    public function __construct(
        public string $cellId,
        public string $manifestJcsHash,
        public string $phpCacheContent,
        public string $openApiYaml,
        public string $wireJson,
        public string $asyncApiYaml,
        public string $mcpToolsJson,
        public int $operationsCount,
        public int $mcpToolsCount,
    ) {
        if (trim($this->cellId) === '') {
            throw new InvalidArgumentException('ManifestCompilationResult cellId must not be empty.');
        }

        // Validate canonical jcs-sha256-v1:<64-hex> format
        new JcsDigest($this->manifestJcsHash);

        if ($this->operationsCount < 0 || $this->mcpToolsCount < 0) {
            throw new InvalidArgumentException('ManifestCompilationResult counts must be >= 0.');
        }
    }

    /** @return array<string, string> Contract filenames and their compiled bytes. */
    public function contractFiles(): array
    {
        return [
            'openapi.yaml' => $this->openApiYaml,
            'wire.json' => $this->wireJson,
            'asyncapi.yaml' => $this->asyncApiYaml,
            'mcp-tools.json' => $this->mcpToolsJson,
        ];
    }
}
