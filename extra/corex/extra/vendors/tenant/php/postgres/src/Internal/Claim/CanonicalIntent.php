<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Claim;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Compact, key-sorted UTF-8 JSON and canonical identifier validators for provisioning/lifecycle intents. */
#[Internal]
final class CanonicalIntent
{
    public static function uuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value) === 1;
    }

    public static function reference(string $value): void
    {
        if ($value === '' || strlen($value) > 128 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D', $value) !== 1 || str_contains($value, '://')) {
            throw new InvalidArgumentException('Invalid safe reference.');
        }
    }

    /** @param array<string, mixed> $fields */
    public static function digest(array $fields): string
    {
        return hash('sha256', self::encode($fields));
    }

    /** @param array<string, mixed> $fields */
    public static function encode(array $fields): string
    {
        return json_encode(self::canonical($fields), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                foreach (array_keys($value) as $key) {
                    if (! is_string($key)) {
                        throw new InvalidArgumentException('Canonical object keys must be strings.');
                    }
                }
                ksort($value, SORT_STRING);
            }

            return array_map(self::canonical(...), $value);
        }
        if (is_string($value) || is_int($value) || is_bool($value) || $value === null) {
            return $value;
        }
        throw new InvalidArgumentException('Unsupported canonical value.');
    }
}
