<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Attributes;

use Attribute;
use Flex\Foundation\Invocation\Enums\OperationAudience;

/** Validation and field projection for handlers dispatched by the platform v2 API. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class OperationSchema
{
    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>  $outputSchema
     * @param  array<string, list<string>>  $inputRules
     * @param  list<string>  $requiredScopes
     * @param  list<string>  $capabilities
     * @param  list<string>|null  $readFields
     * @param  list<string>|null  $writeFields
     */
    public function __construct(
        public array $inputSchema = ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
        public array $outputSchema = ['type' => 'object'],
        public array $inputRules = [],
        public ?string $effectMode = null,
        public array $requiredScopes = [],
        public ?array $readFields = null,
        public ?array $writeFields = null,
        public string $mcpCategory = 'read',
        public OperationAudience $audience = OperationAudience::Admin,
        public array $capabilities = [],
    ) {}
}
