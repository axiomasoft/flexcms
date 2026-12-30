<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Attributes;

/**
 * MCP 2025-11-25 ToolAnnotations required on every #[McpExposure] declaration (K05).
 */
final readonly class ToolAnnotations
{
    public function __construct(
        public bool $readOnlyHint,
        public bool $destructiveHint,
        public bool $idempotentHint,
        public bool $openWorldHint,
    ) {}

    /**
     * @return array{readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool}
     */
    public function toArray(): array
    {
        return [
            'readOnlyHint' => $this->readOnlyHint,
            'destructiveHint' => $this->destructiveHint,
            'idempotentHint' => $this->idempotentHint,
            'openWorldHint' => $this->openWorldHint,
        ];
    }
}
