<?php

declare(strict_types=1);

namespace Flex\Kernel\Support;

use InvalidArgumentException;

/**
 * Shared canonical UUID and RFC 9562 UUIDv7 validation helpers.
 */
final class Uuid
{
    public const string CANONICAL_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD';

    public const string V7_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';

    public static function isValid(string $value): bool
    {
        return preg_match(self::CANONICAL_PATTERN, $value) === 1;
    }

    public static function isValidV7(string $value): bool
    {
        return preg_match(self::V7_PATTERN, $value) === 1;
    }

    public static function assertValid(string $value, string $label = 'UUID'): string
    {
        if (! self::isValid($value)) {
            throw new InvalidArgumentException(sprintf('Invalid %s "%s".', $label, $value));
        }

        return $value;
    }

    public static function assertValidV7(string $value, string $label = 'UUIDv7'): string
    {
        if (! self::isValidV7($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a canonical lowercase RFC 9562 version 7 UUID.', $label));
        }

        return $value;
    }
}
