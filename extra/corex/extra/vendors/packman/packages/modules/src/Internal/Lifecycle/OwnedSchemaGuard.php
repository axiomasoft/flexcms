<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Lifecycle;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Validates SQL identifiers and protects core/system tables from module record claims and purge DDL.
 */
#[Internal]
final class OwnedSchemaGuard
{
    public const string IDENTIFIER = '/\A[A-Za-z_][A-Za-z0-9_]{0,62}\z/';

    public static function isSystemTable(string $table): bool
    {
        $normalized = strtolower($table);

        return str_starts_with($normalized, 'sys_')
            || str_starts_with($normalized, 'mod_')
            || $normalized === 'migrations';
    }

    public static function assertValidClaim(string $recordType, string $reference): void
    {
        if ($recordType === 'table') {
            self::assertIdentifier($reference, 'table');

            if (self::isSystemTable($reference)) {
                throw new InvalidArgumentException("Refusing to claim or purge reserved system table [{$reference}].");
            }

            return;
        }

        if ($recordType === 'column') {
            $parts = explode('.', $reference);

            if (count($parts) !== 2) {
                throw new InvalidArgumentException("Invalid column claim reference [{$reference}]; expected table.column.");
            }

            self::assertIdentifier($parts[0], 'table');
            self::assertIdentifier($parts[1], 'column');

            if (self::isSystemTable($parts[0])) {
                throw new InvalidArgumentException("Refusing to claim or purge column on reserved system table [{$parts[0]}].");
            }

            return;
        }

        if ($recordType === 'index') {
            self::assertIdentifier($reference, 'index');

            if (self::isSystemTable($reference) || str_starts_with(strtolower($reference), 'migrations_')) {
                throw new InvalidArgumentException("Refusing to claim or purge index on reserved system table [{$reference}].");
            }
        }
    }

    public static function assertIdentifier(string $identifier, string $kind): void
    {
        if (preg_match(self::IDENTIFIER, $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid SQL {$kind} identifier [{$identifier}].");
        }
    }
}
