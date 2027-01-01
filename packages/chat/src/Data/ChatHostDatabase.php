<?php

declare(strict_types=1);

namespace Flex\Chat\Data;

use Packman\Config\Exceptions\InvalidConfiguration;

/** Console builds may deliberately omit the default database connection. */
final readonly class ChatHostDatabase
{
    private function __construct(public bool $canRegisterProviders) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $connections = $values['connections'] ?? [];
        $default = $values['default'] ?? '';
        if (! is_string($default) || ! is_array($connections)) {
            throw InvalidConfiguration::forMessage('database.default must be a string and database.connections a map.');
        }

        return new self($connections === [] || $default === '' || array_key_exists($default, $connections));
    }
}
