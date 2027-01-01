<?php

declare(strict_types=1);

namespace Flex\Tools\Attributes;

use Attribute;
use Flex\Operations\Definition\Data\Operation;
use InvalidArgumentException;
use ReflectionClass;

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

    /** Read the compiled SDK policy without reflecting a registered operation on every call. */
    public static function fromOperation(Operation $operation): ?self
    {
        if (! $operation->mcp) {
            return null;
        }

        return new self(
            toolName: $operation->id,
            category: $operation->mcpCategory,
            annotations: new ToolAnnotations(
                readOnlyHint: $operation->readOnlyHint,
                destructiveHint: $operation->destructiveHint,
                idempotentHint: $operation->idempotentHint,
                openWorldHint: $operation->openWorldHint,
            ),
            description: $operation->description,
            requiresElicitation: $operation->requiresElicitation,
        );
    }

    /**
     * @param  class-string  $handlerClass
     */
    public static function fromHandler(string $handlerClass): ?self
    {
        if (! class_exists($handlerClass)) {
            return null;
        }
        $ref = new ReflectionClass($handlerClass);
        $attrs = $ref->getAttributes(self::class);
        if ($attrs !== []) {
            return $attrs[0]->newInstance();
        }
        if ($ref->hasMethod('handle')) {
            $methodAttrs = $ref->getMethod('handle')->getAttributes(self::class);
            if ($methodAttrs !== []) {
                return $methodAttrs[0]->newInstance();
            }
        }

        return null;
    }
}
