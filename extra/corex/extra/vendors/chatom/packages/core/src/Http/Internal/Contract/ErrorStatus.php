<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;

/** The sole mapping from transport-neutral failure categories to HTTP status. */
#[Internal]
final class ErrorStatus
{
    public static function http(ErrorCategory $category): int
    {
        return match ($category) {
            ErrorCategory::MethodNotAllowed => Response::HTTP_METHOD_NOT_ALLOWED,
            ErrorCategory::NotFound => Response::HTTP_NOT_FOUND,
            ErrorCategory::Forbidden => Response::HTTP_FORBIDDEN,
            ErrorCategory::Unauthenticated => Response::HTTP_UNAUTHORIZED,
            ErrorCategory::PreconditionFailed => Response::HTTP_PRECONDITION_FAILED,
            ErrorCategory::Conflict => Response::HTTP_CONFLICT,
            ErrorCategory::RateLimited => Response::HTTP_TOO_MANY_REQUESTS,
            ErrorCategory::TooLarge => Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            ErrorCategory::Unavailable => Response::HTTP_SERVICE_UNAVAILABLE,
            ErrorCategory::NotImplemented => Response::HTTP_NOT_IMPLEMENTED,
            ErrorCategory::Internal => Response::HTTP_INTERNAL_SERVER_ERROR,
            ErrorCategory::Invalid => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }
}
