<?php

declare(strict_types=1);

namespace Chatom\Messages\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when an actor exceeds the allowed rate. Carries the cooldown in
 * seconds for the Retry-After header (mapped to 429).
 */
#[Api(since: '1.0')]
final class RateLimitExceededException extends ChatomException
{
    public function __construct(
        private readonly int $retryAfter,
        string $message = '',
    ) {
        parent::__construct(
            ErrorCode::RateLimitExceeded->value,
            ErrorCode::RateLimitExceeded->category(), $message !== '' ? $message : "Rate limit exceeded, retry after {$retryAfter}s.",
            ['retry_after' => $retryAfter],
        );
    }

    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
