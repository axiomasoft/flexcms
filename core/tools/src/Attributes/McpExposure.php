<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Strict opt-in attribute required for any operation/handler to appear in MCP tools/list or execute via tools/call (K05).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class McpExposure
{
    public function __construct(
        public string $toolName,
        public string $category,
        public ToolAnnotations $annotations,
        public string $description = '',
        public bool $requiresElicitation = false,
    ) {
        if (trim($toolName) === '' || trim($category) === '') {
            throw new InvalidArgumentException('McpExposure requires non-empty toolName and category.');
        }
    }
}
