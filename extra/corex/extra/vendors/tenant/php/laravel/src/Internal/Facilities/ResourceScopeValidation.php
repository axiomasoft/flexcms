<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final class ResourceScopeValidation
{
    public static function assertValid(string $prefix, string $durableRoot, string $ephemeralRoot, string $sessionRoot): void
    {
        if ($prefix === ':'
            || str_starts_with($prefix, ':')
            || ! str_ends_with($prefix, ':')
            || str_starts_with(strtolower($prefix), 'denied:')
            || preg_match('/[\x00-\x1f\x7f]/', $prefix) === 1) {
            throw new InvalidArgumentException('facility_configuration');
        }
        foreach ([$durableRoot, $ephemeralRoot, $sessionRoot] as $root) {
            if (! str_starts_with($root, '/')
                || preg_match('/[\x00-\x1f\x7f]/', $root) === 1
                || in_array('..', explode('/', $root), true)) {
                throw new InvalidArgumentException('facility_configuration');
            }
        }
    }
}
