<?php

declare(strict_types=1);

namespace Flex\Site\Exceptions;

use InvalidArgumentException;

final class InvalidSegmentException extends InvalidArgumentException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
