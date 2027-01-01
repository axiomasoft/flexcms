<?php

declare(strict_types=1);

namespace Flex\Operations\Data;

use Packman\Config\Laravel\ConfigurationValidator;

/** Deployment identities are immutable. Actual connections are resolved per work scope. */
final readonly class SchemaOptions
{
    public function __construct(public SchemaIdentity $budget, public SchemaIdentity $tenant) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($values, ['budget', 'tenant'], 'flex-operations.schema');
        $budget = SchemaIdentity::parse($validator, 'budget', $values['budget'] ?? null);
        $tenant = SchemaIdentity::parse($validator, 'tenant', $values['tenant'] ?? null);
        $validator->failIfAny();

        return new self($budget, $tenant);
    }
}
