<?php

declare(strict_types=1);

namespace Flex\Content\Blueprints;

use Flex\Content\Blueprints\Exceptions\SchemaCompileException;

/**
 * Configurable field naming policy for Blueprint definitions.
 * Keeps domain-specific forbidden names outside packages/content.
 */
final readonly class FieldNamePolicy
{
    /**
     * @param  list<string>  $forbiddenExactNames
     * @param  list<string>  $forbiddenPrefixes
     */
    public function __construct(
        public array $forbiddenExactNames = [],
        public array $forbiddenPrefixes = [],
        public string $errorCode = 'forbidden_field_name',
        public string $reasonLabel = 'forbidden policy',
    ) {}

    public static function none(): self
    {
        return new self;
    }

    /**
     * @param  list<string>  $exactNames
     * @param  list<string>  $prefixes
     */
    public static function forbid(
        array $exactNames,
        array $prefixes = [],
        string $errorCode = 'forbidden_field_name',
        string $reasonLabel = 'forbidden policy',
    ): self {
        return new self(
            forbiddenExactNames: array_map(strtolower(...), $exactNames),
            forbiddenPrefixes: array_map(strtolower(...), $prefixes),
            errorCode: $errorCode,
            reasonLabel: $reasonLabel,
        );
    }

    /**
     * @param  list<string>  $candidateNames
     */
    public function assertAllowed(string $fieldId, array $candidateNames): void
    {
        if ($this->forbiddenExactNames === [] && $this->forbiddenPrefixes === []) {
            return;
        }

        foreach ($candidateNames as $name) {
            if ($name === '') {
                continue;
            }
            $lower = strtolower($name);
            if (in_array($lower, $this->forbiddenExactNames, true)) {
                throw new SchemaCompileException(
                    $this->errorCode,
                    "Field '{$fieldId}' references forbidden attribute '{$name}' ({$this->reasonLabel}).",
                    ['fieldId' => $fieldId, 'attribute' => $name],
                );
            }
            foreach ($this->forbiddenPrefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($lower, $prefix)) {
                    throw new SchemaCompileException(
                        $this->errorCode,
                        "Field '{$fieldId}' references forbidden attribute '{$name}' ({$this->reasonLabel}).",
                        ['fieldId' => $fieldId, 'attribute' => $name],
                    );
                }
            }
        }
    }
}
