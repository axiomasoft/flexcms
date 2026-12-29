<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Configuration;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/** @internal Parses and validates PostgreSQL database_search_path settings. */
#[Internal]
final class SearchPathParser
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/D';

    /** @return non-empty-list<string> */
    public static function parse(mixed $value): array
    {
        if (is_string($value)) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('must not contain control characters');
            }
            $segments = array_map(static fn (string $segment): string => trim($segment, ' '), explode(',', $value));
        } elseif (is_array($value) && array_is_list($value) && $value !== []) {
            $segments = [];
            foreach ($value as $item) {
                if (! is_string($item)) {
                    throw new InvalidArgumentException('must contain only string schema identifiers');
                }
                if (preg_match('/[\x00-\x1f\x7f]/', $item) === 1) {
                    throw new InvalidArgumentException('must not contain control characters');
                }
                $segments[] = $item;
            }
        } else {
            throw new InvalidArgumentException('must be null, a comma-separated string, or a non-empty list of schema identifiers');
        }

        $seen = [];
        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if (preg_match(self::IDENTIFIER_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException(sprintf('contains invalid PostgreSQL schema identifier "%s"', $segment));
            }
            if (isset($seen[$segment])) {
                throw new InvalidArgumentException(sprintf('must not contain duplicate schema "%s"', $segment));
            }
            if ($segment === 'information_schema' || (str_starts_with($segment, 'pg_') && $segment !== 'pg_temp')) {
                throw new InvalidArgumentException(sprintf('must not reference system schema "%s"', $segment));
            }
            if ($segment === 'pg_temp' && $index !== $lastIndex) {
                throw new InvalidArgumentException('must place pg_temp strictly last');
            }
            $seen[$segment] = true;
        }

        if ($segments === ['pg_temp']) {
            throw new InvalidArgumentException('must include at least one non-temporary schema');
        }

        if ($segments[$lastIndex] !== 'pg_temp') {
            $segments[] = 'pg_temp';
        }

        return $segments;
    }
}
