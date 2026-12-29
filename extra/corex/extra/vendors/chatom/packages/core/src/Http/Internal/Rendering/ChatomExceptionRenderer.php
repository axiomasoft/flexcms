<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Rendering;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Http\Internal\Contract\ErrorStatus;
use Chatom\Http\Internal\Contract\Problem;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Support\Internal\Values;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * RFC 9457 rendering for chatom routes. Registration stays lazy via afterResolving.
 */
#[Internal]
final class ChatomExceptionRenderer
{
    public static function register(Application $app): void
    {
        $register = static function (object $handler): void {
            if (! is_callable([$handler, 'renderable'])) {
                return;
            }

            call_user_func([$handler, 'renderable'], static function (Throwable $exception, Request $request): ?Response {
                if (! self::isChatomHttp($request)) {
                    return null;
                }

                if ($exception instanceof ChatomException) {
                    return self::renderChatomException($exception, $request);
                }

                $code = match (true) {
                    $exception instanceof AuthenticationException => ErrorCode::Unauthenticated,
                    $exception instanceof AuthorizationException, $exception instanceof AccessDeniedHttpException => ErrorCode::Unauthorized,
                    $exception instanceof ValidationException => ErrorCode::ValidationFailed,
                    $exception instanceof ModelNotFoundException, $exception instanceof NotFoundHttpException => ErrorCode::NotFound,
                    $exception instanceof MethodNotAllowedHttpException => ErrorCode::MethodNotAllowed,
                    $exception instanceof ThrottleRequestsException => ErrorCode::RateLimitExceeded,
                    $exception instanceof HttpExceptionInterface => match ($exception->getStatusCode()) {
                        401 => ErrorCode::Unauthenticated,
                        403 => ErrorCode::Unauthorized,
                        404 => ErrorCode::NotFound,
                        405 => ErrorCode::MethodNotAllowed,
                        413 => ErrorCode::RequestTooLarge,
                        503 => ErrorCode::ServiceUnavailable,
                        422 => ErrorCode::ValidationFailed,
                        429 => ErrorCode::RateLimitExceeded,
                        default => $exception->getStatusCode() >= 500 ? ErrorCode::InternalError : ErrorCode::RequestFailed,
                    },
                    default => ErrorCode::InternalError,
                };
                $extra = $exception instanceof ValidationException ? ['errors' => Problem::errors(self::validationErrors($exception->errors()))] : [];
                $headers = $exception instanceof HttpExceptionInterface ? self::responseHeaders($exception->getHeaders()) : [];

                $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : ErrorStatus::http($code->category());

                return Problem::json($code->value, $status, match ($code) {
                    ErrorCode::RequestFailed => 'The request could not be completed.',
                    ErrorCode::RequestTooLarge => 'The request payload is too large.',
                    ErrorCode::ServiceUnavailable => 'The service is unavailable.',
                    ErrorCode::Unauthenticated => 'Authentication is required.',
                    ErrorCode::Unauthorized => 'This action is unauthorized.',
                    ErrorCode::ValidationFailed => 'The given data was invalid.',
                    ErrorCode::NotFound => 'The requested resource was not found.',
                    ErrorCode::MethodNotAllowed => 'The request method is not allowed.',
                    ErrorCode::RateLimitExceeded => 'Too many requests.',
                    default => 'An internal error occurred.',
                }, $extra, $request, $headers);
            });
        };
        $app->afterResolving(ExceptionHandler::class, $register);

        if ($app->resolved(ExceptionHandler::class)) {
            $register($app->make(ExceptionHandler::class));
        }
    }

    /**
     * @param  array<array-key, mixed>  $errors
     * @return array<string, list<string>>
     */
    private static function validationErrors(array $errors): array
    {
        $result = [];

        foreach ($errors as $key => $messages) {
            $result[(string) $key] = Values::strings($messages);
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $headers
     * @return array<string, string|list<string>>
     */
    private static function responseHeaders(array $headers): array
    {
        $result = [];

        foreach (Values::record($headers) as $name => $value) {
            $result[$name] = is_array($value) ? Values::strings($value) : Values::string($value);
        }

        return $result;
    }

    /**
     * Package routes own package errors regardless of mount prefix or Accept
     * variant. Foreign Laravel routes are never intercepted.
     */
    private static function isChatomHttp(Request $request): bool
    {
        $route = $request->route();

        if ($route !== null) {
            $name = $route->getName();

            return is_string($name) && str_starts_with($name, 'chatom.');
        }

        // A 405 is raised before route binding; match registered route paths without method.
        foreach (resolve('router')->getRoutes()->getRoutes() as $candidate) {
            $name = $candidate->getName();

            if (is_string($name) && str_starts_with($name, 'chatom.') && $candidate->matches($request, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the JSON error response for a chatom exception, status-mapped by category.
     */
    private static function renderChatomException(ChatomException $exception, Request $request): JsonResponse
    {
        if ($exception instanceof MessageRejectedException) {
            $problem = resolve(RejectionReasons::class)->problem($exception->reason());

            if ($problem !== null) {
                // An unowned reason never reaches the wire: report it and answer like any other server fault.
                report(PipelineViolationException::because('-', '-', $problem));

                return Problem::json(ErrorCode::InternalError->value, 500, 'An internal error occurred.', [], $request);
            }
        }

        $extra = $exception instanceof MessageRejectedException ? ['reason' => $exception->reason()->code()] : [];
        $headers = $exception instanceof RateLimitExceededException ? ['Retry-After' => (string) $exception->retryAfter()] : [];

        $status = ErrorStatus::http($exception->category());
        $detail = $status >= 500 && ! app()->hasDebugModeEnabled() ? 'An internal error occurred.' : $exception->getMessage();

        return Problem::json($exception->errorCode(), $status, $detail, $extra, $request, $headers);
    }
}
