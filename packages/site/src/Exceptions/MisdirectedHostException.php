<?php

declare(strict_types=1);

namespace FlexCMS\Site\Exceptions;

use RuntimeException;

final class MisdirectedHostException extends RuntimeException
{
    public const int HTTP_STATUS = 421;

    public const string ERROR_CODE = 'misdirected_host';

    public function __construct(string $message = 'Host is not bound to any active site.')
    {
        parent::__construct($message, self::HTTP_STATUS);
    }
}
