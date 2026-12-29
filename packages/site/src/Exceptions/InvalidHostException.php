<?php

declare(strict_types=1);

namespace FlexCMS\Site\Exceptions;

use RuntimeException;

final class InvalidHostException extends RuntimeException
{
    public const int HTTP_STATUS = 400;

    public const string ERROR_CODE = 'invalid_host';

    public function __construct(string $message = 'Invalid or duplicate Host header.')
    {
        parent::__construct($message, self::HTTP_STATUS);
    }
}
