<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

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
