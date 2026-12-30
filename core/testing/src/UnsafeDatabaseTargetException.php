<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use RuntimeException;
use Throwable;

final class UnsafeDatabaseTargetException extends RuntimeException
{
    public const int EXIT_CODE = 99;

    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, self::EXIT_CODE, $previous);
    }
}
