<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Chatom\Schema\Enums\IdStrategy;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Whether a lookup value is the canonical spelling of a primary key of an id strategy. A value that cannot be a key is
 * answered as "no row" without querying, on every driver: PostgreSQL would raise a type error instead of a miss, and
 * SQLite/MySQL would coerce `01` or `1abc` to the integer key 1, so one row would answer to many identifiers.
 *
 * String keys have one canonical case, the one chatom generates: lowercase uuid (`Str::uuid7()`, uuid5 for direct
 * channels) and uppercase ulid (`Str::ulid()`). The other case is not a key either: PostgreSQL's uuid type and MySQL's
 * case-insensitive collations would find the row, SQLite would not.
 */
#[Internal]
final class KeyShape
{
    /**
     * Bind a canonical bigint decimal as an int so MySQL does not compare it as a double.
     * A non-canonical spelling stays a string. Uuid and ulid stay strings.
     */
    public static function bind(string $strategy, string|int $id): string|int
    {
        if ($strategy !== IdStrategy::Bigint->value || is_int($id)) {
            return $id;
        }

        return self::isBigint($id) ? (int) $id : $id;
    }

    public static function accepts(string $strategy, string $id): bool
    {
        return match (IdStrategy::from($strategy)) {
            IdStrategy::Uuid7 => Str::isUuid($id) && $id === strtolower($id),
            IdStrategy::Ulid => Str::isUlid($id) && $id === strtoupper($id),
            IdStrategy::Bigint => self::isBigint($id),
        };
    }

    private static function isBigint(string $id): bool
    {
        // Canonical decimal only: a leading zero or sign is another spelling of the same key, not a key.
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $id) !== 1) {
            return false;
        }

        // Compare decimal strings so an overflowing cast cannot alter the bound.
        return strlen($id) < 19 || (strlen($id) === 19 && strcmp($id, '9223372036854775807') <= 0);
    }
}
