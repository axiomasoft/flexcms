<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Product-neutral boundary schema policy (S11, S17).
 *
 * Host composition bridges inject product-specific forbidden identity/context claim names
 * while keeping the chassis defaults strictly domain-neutral.
 */
final readonly class BoundarySchemaPolicy
{
    /**
     * @param  list<string>  $forbiddenFieldNames
     */
    public function __construct(
        public array $forbiddenFieldNames = [
            'tenant_id',
            'actor_id',
            'scope',
            'grants',
            'policy_epoch',
            'incarnation',
        ],
        public string $nonMonetaryNumberMarker = 'x-non-monetary',
        public bool $requireAdditionalPropertiesFalseOnInput = true,
    ) {
        if (trim($this->nonMonetaryNumberMarker) === '') {
            throw new InvalidArgumentException('BoundarySchemaPolicy nonMonetaryNumberMarker must not be empty.');
        }

        foreach ($this->forbiddenFieldNames as $name) {
            if (trim($name) === '') {
                throw new InvalidArgumentException('BoundarySchemaPolicy forbiddenFieldNames must contain non-empty strings.');
            }
        }
    }

    #[\NoDiscard]
    public function isForbiddenField(string $fieldName): bool
    {
        $lower = strtolower($fieldName);
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $fieldName));
        $compact = str_replace('_', '', $lower);

        foreach ($this->forbiddenFieldNames as $forbidden) {
            $normalizedForbidden = strtolower($forbidden);
            $compactForbidden = str_replace('_', '', $normalizedForbidden);
            if ($lower === $normalizedForbidden || $snake === $normalizedForbidden || $compact === $compactForbidden) {
                return true;
            }
        }

        return false;
    }
}
