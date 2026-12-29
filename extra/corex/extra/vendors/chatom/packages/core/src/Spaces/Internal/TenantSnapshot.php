<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Packman\Attributes\Internal;

/** An explicit central snapshot must match as strictly as an active tenant. */
#[Internal]
final class TenantSnapshot
{
    public static function verify(?string $expected, TenantContext $host): void
    {
        $current = $host->current();
        if ($current?->value !== $expected) {
            throw TenantContextMismatchException::between($expected === null ? null : TenantKey::from($expected), $current);
        }
    }
}
