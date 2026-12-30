<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Problem;

enum ProblemCategory: string
{
    case Validation = 'validation';
    case Authentication = 'authentication';
    case Authorization = 'authorization';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case PreconditionFailed = 'precondition_failed';
    case EntitlementRequired = 'entitlement_required';
    case RateLimited = 'rate_limited';
    case Timeout = 'timeout';
    case Unavailable = 'unavailable';
    case Internal = 'internal';

    public function defaultHttpStatus(): int
    {
        return match ($this) {
            self::Validation => 422,
            self::Authentication => 401,
            self::Authorization => 403,
            self::NotFound => 404,
            self::Conflict => 409,
            self::PreconditionFailed => 412,
            self::EntitlementRequired => 402,
            self::RateLimited => 429,
            self::Timeout => 504,
            self::Unavailable => 503,
            self::Internal => 500,
        };
    }

    public function isDefaultRetryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::Timeout, self::Unavailable => true,
            default => false,
        };
    }
}
