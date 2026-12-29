<?php

declare(strict_types=1);

namespace AzGuard\Kernel\Internal;

use AzGuard\Exceptions\Identity\InvalidPermissionKeyException;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use Packman\Attributes\Internal;

/**
 * Segment-wise coverage of a local permission key by a grant pattern; no regex is built from input.
 */
#[Internal]
final class PatternMatcher
{
    private function __construct() {}

    /**
     * `p.*` covers exactly one segment after `p.`, `p.**` covers one or more, an exact pattern covers itself.
     *
     * @throws InvalidPermissionKeyException when the pattern or the key violates the grammar
     */
    public static function covers(string $pattern, string $local): bool
    {
        PermissionGrammar::assertPattern($pattern);
        PermissionGrammar::assertLocalKey($local);

        return self::coversValidated($pattern, $local);
    }

    /**
     * `covers()` for values that already passed the grammar: pattern and key value objects and compiled roles. The
     * decision path calls this for every pattern of every role, so it skips the second validation.
     *
     * @internal
     */
    public static function coversValidated(string $pattern, string $local): bool
    {
        if ($pattern === $local) {
            return true;
        }

        if (! str_ends_with($pattern, '*')) {
            return false;
        }

        if (str_ends_with($pattern, '.**')) {
            $prefixLength = strlen($pattern) - 2;

            return strlen($local) > $prefixLength && strncmp($local, $pattern, $prefixLength) === 0;
        }

        if (str_ends_with($pattern, '.*')) {
            $prefixLength = strlen($pattern) - 1;

            return strlen($local) > $prefixLength
                && strncmp($local, $pattern, $prefixLength) === 0
                && strpos($local, '.', $prefixLength) === false;
        }

        return false;
    }
}
