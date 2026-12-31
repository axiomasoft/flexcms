<?php

declare(strict_types=1);

namespace Flex\Setup;

final class InstallFailure extends \RuntimeException
{
    /** @phpstan-assert true $ok */
    public static function check(bool $ok, string $code): void
    {
        if (! $ok) {
            throw new self($code);
        }
    }
}
