<?php

declare(strict_types=1);

namespace Chatom\Errors\Enums;

use Packman\Attributes\Api;

/**
 * Transport-agnostic class of a failure. The HTTP layer owns the one category -> status map
 * (Chatom\Http\Internal\Contract\ErrorStatus); companion codes pick a category instead of a status.
 */
#[Api(since: '1.0')]
enum ErrorCategory: string
{
    case MethodNotAllowed = 'method_not_allowed';
    case Invalid = 'invalid';
    case Unauthenticated = 'unauthenticated';
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case PreconditionFailed = 'precondition_failed';
    case TooLarge = 'too_large';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';
    case NotImplemented = 'not_implemented';
    case Internal = 'internal';
}
