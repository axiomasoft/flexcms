<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Errors\Enums\ErrorCode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Packman\Attributes\Internal;

/**
 * Package JSON error responses. Used by the exception renderer and by HTTP-only
 * contract rejections (limits, cursors, If-Match) that are not domain exceptions.
 */
#[Internal]
final class HttpError
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public static function json(ErrorCode $code, string $message, array $extra = []): JsonResponse
    {
        return Problem::json($code->value, ErrorStatus::http($code->category()), $message, $extra);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(array $errors, string $message = 'The given data was invalid.'): never
    {
        throw new HttpResponseException(Problem::json(
            ErrorCode::ValidationFailed->value, 422, $message, ['errors' => Problem::errors($errors)],
        ));
    }

    public static function abort(ErrorCode $code, string $message): never
    {
        throw new HttpResponseException(self::json($code, $message));
    }
}
