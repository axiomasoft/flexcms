<?php

declare(strict_types=1);

namespace FlexStore\Core\Exceptions;

use RuntimeException;

final class StoreDenied extends RuntimeException
{
    public function __construct(string $reason = 'denied', int $status = 403)
    {
        parent::__construct($reason, $status);
    }

    public function httpStatus(): int
    {
        $code = $this->getCode();

        return $code >= 400 && $code < 600 ? $code : 403;
    }
}
