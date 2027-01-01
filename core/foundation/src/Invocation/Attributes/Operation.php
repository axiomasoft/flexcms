<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Attributes;

use Attribute;

/**
 * Single declarative contract for a platform operation handler.
 *
 * Read at module-discovery/compile time to feed `OperationRegistry` (HTTP `/api/v2/*`),
 * MCP (`tools/list` & `tools/call`), CLI (`flex:op:run`), and `OperationBus` dispatch.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Operation
{
    /**
     * @param  'GET'|'POST'|'PUT'|'PATCH'|'DELETE'  $method
     * @param  'query'|'command'  $mode
     * @param  'forbidden'|'optional'|'required'  $idempotency
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>  $outputSchema
     * @param  array<string, list<string>>  $inputRules
     * @param  list<string>  $requiredScopes
     * @param  list<string>|null  $readFields
     * @param  list<string>|null  $writeFields
     */
    public function __construct(
        public string $id,
        public string $method,
        public string $path,
        public string $ability,
        public string $mode = 'query',
        public string $idempotency = 'forbidden',
        public int $successStatus = 200,
        public array $inputSchema = ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
        public array $outputSchema = ['type' => 'object'],
        public array $inputRules = [],
        public ?string $effectMode = null,
        public array $requiredScopes = [],
        public ?array $readFields = null,
        public ?array $writeFields = null,
        public bool $mcp = false,
        public string $mcpCategory = 'read',
        public string $description = '',
        public bool $readOnlyHint = true,
        public bool $destructiveHint = false,
        public bool $idempotentHint = true,
        public bool $openWorldHint = false,
        public bool $requiresElicitation = false,
        public string $version = 'v2',
    ) {}
}
