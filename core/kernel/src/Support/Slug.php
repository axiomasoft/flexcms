<?php

declare(strict_types=1);

namespace Flex\Kernel\Support;

use InvalidArgumentException;

/**
 * Shared DNS- and wire-safe slug validation and normalization helpers.
 */
final class Slug
{
    public const string DNS_PATTERN = '/\A[a-z][a-z0-9-]{1,63}\z/D';

    public const string APP_WIRE_PATTERN = '/\A[a-z](?:[a-z0-9]|-(?=[a-z0-9])){1,47}\z/D';

    public static function isValid(string $value, string $pattern = self::DNS_PATTERN): bool
    {
        return preg_match($pattern, $value) === 1;
    }

    public static function assertValid(string $value, string $label = 'slug', string $pattern = self::DNS_PATTERN): string
    {
        if (! self::isValid($value, $pattern)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s "%s": does not match required slug pattern.',
                $label,
                $value,
            ));
        }

        return $value;
    }

    public static function toWirePrefix(string $slug): string
    {
        return str_replace('-', '_', strtolower($slug));
    }

    /**
     * Rejects pairs like `a-b` and `a_b` that normalize to the same wire prefix.
     *
     * @param  list<string>  $slugs
     */
    public static function assertNoWirePrefixCollision(array $slugs): void
    {
        /** @var array<string, string> $seen */
        $seen = [];
        foreach ($slugs as $slug) {
            if ($slug === '') {
                throw new InvalidArgumentException('App slug must be non-empty.');
            }
            $prefix = self::toWirePrefix($slug);
            if (isset($seen[$prefix]) && $seen[$prefix] !== $slug) {
                throw new InvalidArgumentException(sprintf(
                    'App identifier wire-prefix collision between "%s" and "%s" (both normalize to "%s").',
                    $seen[$prefix],
                    $slug,
                    $prefix,
                ));
            }
            $seen[$prefix] = $slug;
        }
    }
}
