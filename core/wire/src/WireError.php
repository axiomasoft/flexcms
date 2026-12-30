<?php

declare(strict_types=1);

namespace FlexCMS\Wire;

use InvalidArgumentException;
use RuntimeException;

class WireError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $detail,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_.]{1,95}\z/', $errorCode) !== 1
            || $status < 400 || $status > 599 || $detail === ''
            || ! mb_check_encoding($detail, 'UTF-8') || mb_strlen($detail, 'UTF-8') > 1000
            || ($retryAfter !== null && ($retryAfter < 0 || $retryAfter > 86_400))
        ) {
            throw new InvalidArgumentException('Invalid Wire problem fields.');
        }

        parent::__construct($detail, $status);
    }
}
