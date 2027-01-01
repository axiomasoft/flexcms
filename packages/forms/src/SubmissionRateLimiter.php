<?php

declare(strict_types=1);

namespace Flex\Forms;

use Illuminate\Cache\RateLimiter;

final readonly class SubmissionRateLimiter
{
    private const int MAX_ATTEMPTS_PER_MINUTE = 10;

    public function __construct(private RateLimiter $limiter) {}

    public function allow(string $key): bool
    {
        if ($this->limiter->tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            return false;
        }
        $this->limiter->hit($key, 60);

        return true;
    }
}
