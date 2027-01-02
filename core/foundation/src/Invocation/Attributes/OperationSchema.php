<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Attributes;

use Attribute;
use Flex\Foundation\Invocation\Enums\OperationAudience;

/**
 * Validation and field projection for handlers dispatched by the platform v2 API.
 *
 * `inputSchema` is enforced before the handler runs. `inputRules` replace it when JSON Schema is not expressive enough.
 */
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

    /** @param array<string, mixed> $schema */
    public function withInput(array $schema): self
    {
        return new self(...['inputSchema' => $schema] + get_object_vars($this));
    }
}
