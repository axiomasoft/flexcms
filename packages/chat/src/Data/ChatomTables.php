<?php

declare(strict_types=1);

namespace Flex\Chat\Data;

use Packman\Config\Exceptions\InvalidConfiguration;

/** Only table mapping belongs to this integration. Chatom validates its other settings. */
final readonly class ChatomTables
{
    /** @param array<string, string> $names */
    private function __construct(public string $prefix, public array $names) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $prefix = $values['table_prefix'] ?? 'chatom_';
        $names = $values['table_names'] ?? [];
        if (! is_string($prefix) || $prefix === '' || ! is_array($names)) {
            throw InvalidConfiguration::forMessage('Chatom needs a non-empty table prefix and a table name map.');
        }
        foreach ($names as $logical => $physical) {
            if (! is_string($logical) || $logical === '' || ! is_string($physical) || $physical === '') {
                throw InvalidConfiguration::forMessage('chatom.table_names requires non-empty string keys and values.');
            }
        }

        return new self(str_ends_with($prefix, '_') ? $prefix : $prefix.'_', $names);
    }
}
