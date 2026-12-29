<?php

declare(strict_types=1);

namespace Vaulter\Http\Problems;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Vaulter\Configuration\RoutesOptions;
use Vaulter\Database\DatabaseErrorMapper;
use Vaulter\Exceptions\Concerns\ProvidesProblemDetails;
use Vaulter\Exceptions\Contracts\ProblemException;
use Vaulter\Http\Middleware\AssignCorrelationId;
use Vaulter\Http\Support\VaulterVersionedRoute;
use Vaulter\Modules\ModuleGraphException;

/**
 * Answers every failure of a versioned route as RFC 9457 `application/problem+json`.
 * The body never carries an exception message: `detail` comes from lang and `meta`
 * passes an allowlist, so internals cannot leak to a client. The `retryable` extension
 * member comes from the code's spec (architecture#errors); a `with_backoff` code carries
 * `Retry-After` when its exception names the delay.
 */
#[Internal]
final readonly class ProblemRenderer
{
    private const string API_VERSION = '1';

    /** Keys that must never reach a client, at any depth of `meta`. */
    private const array FORBIDDEN_META_KEYS = ['path', 'storage_key', 'tenant_id', 'token', 'sql', 'trace', 'file', 'line', 'password', 'secret'];

    /**
     * Protocol headers a framework exception may hand on to the client. A range
     * refusal reports the plaintext length in Content-Range.
     */
    private const array PASSTHROUGH_HEADERS = ['Retry-After', 'Allow', 'Tus-Resumable', 'Tus-Version', 'Accept-Ranges', 'Content-Range'];

    public function __construct(
        private ProblemCatalog $catalog,
        private RoutesOptions $routes,
        private Translator $translator,
        private LoggerInterface $logger,
    ) {}

    /**
     * Whether the request belongs to the versioned API: a matched `vaulter.v1.*` or
     * `vaulter.<module>.v1.*` route, or a path under a core/satellite v1 prefix
     * (a 404/405 never matches a route). Host routes and unversioned routes are untouched.
     */
    public function handles(Request $request): bool
    {
        return self::isVersioned($request, $this->routes);
    }

    public static function isVersioned(Request $request, RoutesOptions $routes): bool
    {
        return VaulterVersionedRoute::matches($request, $routes->prefix);
    }

    public function render(Throwable $e, Request $request): ?Response
    {
        // A prepared response (redirect, abort(response())) is the caller's own answer.
        // The invalid-graph catch-all is a package route on the prefix, not only under /v1.
        // Leaving ModuleGraphException to the framework turns that 503 into a 500.
        if ($e instanceof HttpResponseException) {
            return null;
        }
        if (!$this->handles($request) && !$this->invalidGraphOnPackagePrefix($e, $request)) {
            return null;
        }

        [$status, $code, $errors, $meta, $headers] = $this->classify($e);

        $requestId = $this->requestId($request);
        $detail = $this->catalog->detail($code, $meta);
        if ($e instanceof ProblemException) {
            // The field map of a domain error carries the exception message, which is
            // written for logs; the client gets the localized detail under the same keys.
            $errors = array_map(static fn (): array => $detail === null ? [] : [$detail], $errors);
        }
        $title = $this->catalog->title($code) ?? (Response::$statusTexts[$status] ?? 'Error');
        // An unknown code (a bare http_<status>) promises nothing: the client must not retry it blindly.
        $retryable = $this->catalog->spec($code)->retryable ?? Retryable::Never;

        return new JsonResponse(
            [
                'type' => $this->catalog->type($code),
                'title' => $title,
                'status' => $status,
                'code' => $code,
                'detail' => $detail,
                'retryable' => $retryable->value,
                'request_id' => $requestId,
                'errors' => $errors === [] ? null : $errors,
                'meta' => $meta === [] ? new stdClass : $meta,
            ],
            $status,
            $headers + [
                'Content-Type' => 'application/problem+json',
                'Content-Language' => $this->translator->getLocale(),
                'Cache-Control' => 'private, no-store',
                'X-Vaulter-Api-Version' => self::API_VERSION,
                'X-Request-Id' => $requestId,
            ],
        );
    }

    /**
     * @return array{0: int, 1: string, 2: array<array-key, mixed>, 3: array<array-key, mixed>, 4: array<string, string>}
     */
    private function classify(Throwable $e): array
    {
        if ($e instanceof ProblemException) {
            $details = $e->problemDetails();
            $errors = [];
            foreach ($details as $key => $value) {
                if (strcasecmp($key, 'errors') === 0) {
                    $errors = is_array($value) ? $value : [];
                    unset($details[$key]);
                }
            }

            return [$e->httpStatus(), $e->problemCode(), $errors, $this->redact($details, $e->problemCode(), $e->getMessage()), self::headersOf($e)];
        }

        if ($e instanceof ValidationException) {
            return [422, 'validation_failed', $e->errors(), [], []];
        }

        if ($e instanceof AuthenticationException) {
            return [401, 'actor_required', [], [], []];
        }

        if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
            return [403, 'permission_denied', [], [], []];
        }

        // The framework wraps a Gate denial that carries a status into a plain HttpException.
        // A denial that hides the resource as 404 stays as indistinguishable as any unknown one.
        if ($e instanceof HttpExceptionInterface && $e->getPrevious() instanceof AuthorizationException) {
            return match ($e->getStatusCode()) {
                403 => [403, 'permission_denied', [], [], []],
                404 => [404, 'node_not_found', [], [], []],
                default => [$e->getStatusCode(), 'http_'.$e->getStatusCode(), [], [], []],
            };
        }

        if ($e instanceof ModelNotFoundException || ($e instanceof NotFoundHttpException && $e->getPrevious() instanceof ModelNotFoundException)) {
            return [404, 'node_not_found', [], [], []];
        }

        if ($e instanceof ThrottleRequestsException) {
            return [429, 'rate_limited', [], [], $this->passthrough($e)];
        }

        if ($e instanceof NotFoundHttpException) {
            return [404, 'route_not_found', [], [], []];
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            return [405, 'method_not_allowed', [], [], $this->passthrough($e)];
        }

        if ($e instanceof PostTooLargeException) {
            return [413, 'payload_too_large', [], [], []];
        }

        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() >= 400) {
            return [$e->getStatusCode(), 'http_'.$e->getStatusCode(), [], [], $this->passthrough($e)];
        }

        if (DatabaseErrorMapper::isForeignKeyViolation($e)) {
            return [409, 'foreign_key_violation', [], [], []];
        }

        return [500, 'internal_error', [], [], []];
    }

    /**
     * @param  array<array-key, mixed> $meta
     * @return array<array-key, mixed>
     */
    private function redact(array $meta, string $code, string $message): array
    {
        // Objects are not walked by the allowlist; the JSON form is what the client would get.
        $normalized = json_decode((string) json_encode($meta, JSON_PARTIAL_OUTPUT_ON_ERROR), true);
        $removed = [];
        $clean = $this->strip(is_array($normalized) ? $normalized : [], '', $message, $removed);
        if ($removed !== []) {
            $this->logger->warning('Vaulter problem meta carried forbidden keys or the exception message; they were dropped.', ['code' => $code, 'keys' => $removed]);
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed> $value
     * @param  list<string>            $removed
     * @return array<array-key, mixed>
     */
    private function strip(array $value, string $path, string $message, array &$removed): array
    {
        $clean = [];
        foreach ($value as $key => $item) {
            // Input keys can carry the message too; never retain or log their path.
            if (is_string($key) && $message !== '' && str_contains($key, $message)) {
                $removed[] = '[redacted]';

                continue;
            }
            $here = $path === '' ? (string) $key : $path.'.'.$key;
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_META_KEYS, true)) {
                $removed[] = $here;

                continue;
            }
            // The message is written for logs; a leaf that carries it never reaches a client.
            if (is_string($item) && $message !== '' && str_contains($item, $message)) {
                $removed[] = $here;

                continue;
            }
            $clean[$key] = is_array($item) ? $this->strip($item, $here, $message, $removed) : $item;
        }

        return $clean;
    }

    /**
     * @return array<string, string>
     */
    private function passthrough(HttpExceptionInterface $e): array
    {
        $headers = [];
        foreach ($e->getHeaders() as $name => $value) {
            foreach (self::PASSTHROUGH_HEADERS as $allowed) {
                if (strcasecmp((string) $name, $allowed) === 0 && is_scalar($value)) {
                    $headers[$allowed] = (string) $value;
                }
            }
        }

        return $headers;
    }

    /**
     * The headers an exception asks for (`problemHeaders()` of {@see ProvidesProblemDetails}),
     * kept to string pairs.
     *
     * @return array<string, string>
     */
    public static function headersOf(Throwable $e): array
    {
        $headers = method_exists($e, 'problemHeaders') ? $e->problemHeaders() : [];
        $strings = [];
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    $strings[$name] = (string) $value;
                }
            }
        }

        return $strings;
    }

    private function requestId(Request $request): string
    {
        return AssignCorrelationId::resolve($request);
    }

    /**
     * The catch-all mounted while the module graph is invalid lives on the package prefix
     * (`api/vaulter`, `api/vaulter/not-v1`), which is not the versioned surface. It still
     * answers 503 `module_graph_invalid`.
     */
    private function invalidGraphOnPackagePrefix(Throwable $e, Request $request): bool
    {
        if (!$e instanceof ModuleGraphException) {
            return false;
        }

        $prefix = trim($this->routes->prefix, '/');

        return $prefix !== '' && $request->is($prefix, $prefix.'/*');
    }
}
