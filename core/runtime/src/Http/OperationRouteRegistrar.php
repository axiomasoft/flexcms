<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Http;

use Closure;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Runtime\Json\StrictJsonLexicalGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Neutral Ring-0 registrar for declarative Action/Query REST and Wire endpoints.
 */
final class OperationRouteRegistrar
{
    /**
     * Register routes described by plain neutral operation metadata arrays.
     *
     * Each entry supports:
     * - method: HTTP verb ('GET', 'POST', 'PUT', 'PATCH', 'DELETE')
     * - path: URI path (absolute or relative to active router group prefix)
     * - handler: class-string with execute($input, $context)
     * - input: class-string for the input DTO
     * - operation_id: canonical operation identifier
     * - mutation: bool (default false)
     * - success_status: int (default 200)
     * - route_name: ?string
     * - middleware: list<string>
     * - where_uuid: list<string>
     * - where: array<string, string>
     * - from_route: array<string, string> (routeParam => dtoParam)
     * - from_query: array<string, string> (queryParam => dtoParam)
     * - envelope_key: ?string (e.g. 'data' for legacy V1 wrapping, null for raw payload)
     * - reject_floats: bool (default true)
     * - require_idempotency_key: bool (default false)
     *
     * @param  list<array<string, mixed>>  $specs
     * @param  Closure(Request, array<string, mixed>): object  $contextFactory
     * @param  null|Closure(Throwable, Request, array<string, mixed>): ?Response  $errorMapper
     * @param  null|Closure(mixed, Request, array<string, mixed>): Response  $responder
     */
    public static function registerRoutes(
        Router $router,
        Application $app,
        array $specs,
        Closure $contextFactory,
        ?Closure $errorMapper = null,
        ?Closure $responder = null,
    ): void {
        $guard = new StrictJsonLexicalGuard;
        $jcs = new JcsCanonicalizer;

        foreach ($specs as $spec) {
            $method = strtoupper((string) $spec['method']);
            $path = (string) $spec['path'];

            $route = $router->match(
                [$method],
                $path,
                static function (Request $request) use ($app, $spec, $guard, $jcs, $contextFactory, $errorMapper, $responder): Response {
                    return self::dispatch($request, $app, $spec, $guard, $jcs, $contextFactory, $errorMapper, $responder);
                },
            );

            if (isset($spec['route_name']) && is_string($spec['route_name']) && $spec['route_name'] !== '') {
                $route->name($spec['route_name']);
            }
            if (isset($spec['middleware']) && is_array($spec['middleware']) && $spec['middleware'] !== []) {
                $route->middleware($spec['middleware']);
            }
            if (isset($spec['where_uuid']) && is_array($spec['where_uuid']) && $spec['where_uuid'] !== []) {
                $route->whereUuid($spec['where_uuid']);
            }
            if (isset($spec['where']) && is_array($spec['where']) && $spec['where'] !== []) {
                $route->where($spec['where']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  Closure(Request, array<string, mixed>): object  $contextFactory
     * @param  null|Closure(Throwable, Request, array<string, mixed>): ?Response  $errorMapper
     * @param  null|Closure(mixed, Request, array<string, mixed>): Response  $responder
     */
    private static function dispatch(
        Request $request,
        Application $app,
        array $spec,
        StrictJsonLexicalGuard $guard,
        JcsCanonicalizer $jcs,
        Closure $contextFactory,
        ?Closure $errorMapper,
        ?Closure $responder,
    ): Response {
        try {
            $payload = self::decodePayload($request, $spec, $guard, $jcs);
            /** @var class-string $inputClass */
            $inputClass = (string) $spec['input'];
            $input = self::hydrateDto($inputClass, $payload, $request, $spec);
            $context = $contextFactory($request, $spec);
            $handler = $app->make((string) $spec['handler']);
            if (! is_object($handler) || ! method_exists($handler, 'execute')) {
                throw new \LogicException('Operation handler must expose execute().');
            }
            $output = $handler->execute($input, $context);

            if ($responder !== null) {
                return $responder($output, $request, $spec);
            }

            $status = (int) ($spec['success_status'] ?? 200);
            if ($status === 204) {
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            }

            $body = self::normalizeValue($output);
            $envelopeKey = $spec['envelope_key'] ?? null;
            if (is_string($envelopeKey) && $envelopeKey !== '') {
                $body = [$envelopeKey => $body];
            }

            return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
        } catch (Throwable $error) {
            if ($errorMapper !== null) {
                $mapped = $errorMapper($error, $request, $spec);
                if ($mapped !== null) {
                    return $mapped;
                }
            }

            throw $error;
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private static function decodePayload(
        Request $request,
        array $spec,
        StrictJsonLexicalGuard $guard,
        JcsCanonicalizer $jcs,
    ): array {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD', 'DELETE'], true) && trim($request->getContent()) === '') {
            return [];
        }

        $raw = $request->getContent();
        if (trim($raw) === '') {
            return [];
        }

        $decoded = $guard->decodeStrict($raw);
        if (array_is_list($decoded) && $decoded !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.validation_failed',
                detail: 'Request JSON body must be an object.',
                retryable: false,
                httpStatusOverride: 422,
            );
        }

        if (($spec['reject_floats'] ?? true) === true) {
            try {
                $jcs->canonicalize($raw, zeroFloat: true);
            } catch (Throwable $error) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: 'Request JSON body contains invalid numeric literals.',
                    retryable: false,
                    httpStatusOverride: 422,
                    previous: $error,
                );
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  class-string  $dtoClass
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $spec
     */
    private static function hydrateDto(string $dtoClass, array $body, Request $request, array $spec): object
    {
        $reflection = new ReflectionClass($dtoClass);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $merged = $body;
        $providedFields = array_map('strval', array_keys($body));

        $route = $request->route();
        $fromRoute = is_array($spec['from_route'] ?? null) ? $spec['from_route'] : [];
        foreach ($fromRoute as $routeParam => $dtoParam) {
            $value = $route !== null ? $route->parameter((string) $routeParam) : null;
            if ($value !== null) {
                $merged[(string) $dtoParam] = $value;
            }
        }
        if ($route !== null) {
            foreach ($route->parameters() as $param => $value) {
                $camel = self::toCamel((string) $param);
                if (! array_key_exists((string) $param, $merged) && ! array_key_exists($camel, $merged)) {
                    $merged[(string) $param] = $value;
                }
            }
        }

        $fromQuery = is_array($spec['from_query'] ?? null) ? $spec['from_query'] : [];
        foreach ($fromQuery as $queryParam => $dtoParam) {
            if ($request->query->has((string) $queryParam)) {
                $merged[(string) $dtoParam] = $request->query->get((string) $queryParam);
            }
        }
        foreach ($request->query->all() as $param => $value) {
            $camel = self::toCamel((string) $param);
            if (! array_key_exists((string) $param, $merged) && ! array_key_exists($camel, $merged)) {
                $merged[(string) $param] = $value;
            }
        }

        $args = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if ($name === 'providedFields') {
                $args[] = $providedFields;

                continue;
            }
            $snake = self::toSnake($name);
            $hasValue = array_key_exists($name, $merged) || array_key_exists($snake, $merged);

            if (! $hasValue) {
                if ($parameter->isDefaultValueAvailable()) {
                    $args[] = $parameter->getDefaultValue();

                    continue;
                }
                if ($parameter->allowsNull()) {
                    $args[] = null;

                    continue;
                }
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'protocol.validation_failed',
                    detail: sprintf('Missing required parameter "%s".', $snake),
                    retryable: false,
                    httpStatusOverride: 422,
                );
            }

            $rawValue = array_key_exists($name, $merged) ? $merged[$name] : $merged[$snake];
            $args[] = self::coerceParameter($parameter, $rawValue);
        }

        return $reflection->newInstanceArgs($args);
    }

    private static function coerceParameter(ReflectionParameter $parameter, mixed $value): mixed
    {
        if ($value === null) {
            if ($parameter->allowsNull()) {
                return null;
            }
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'protocol.validation_failed',
                detail: sprintf('Parameter "%s" cannot be null.', $parameter->getName()),
                retryable: false,
                httpStatusOverride: 422,
            );
        }

        $type = $parameter->getType();
        if (! $type instanceof ReflectionNamedType) {
            return $value;
        }

        $typeName = $type->getName();
        if ($typeName === 'string') {
            if (! is_string($value)) {
                throw self::invalidParam($parameter->getName());
            }

            return $value;
        }
        if ($typeName === 'int') {
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/\A-?[0-9]+\z/', $value) === 1) {
                return (int) $value;
            }
            throw self::invalidParam($parameter->getName());
        }
        if ($typeName === 'bool') {
            if (is_bool($value)) {
                return $value;
            }
            if ($value === 'true' || $value === '1' || $value === 1) {
                return true;
            }
            if ($value === 'false' || $value === '0' || $value === 0) {
                return false;
            }
            throw self::invalidParam($parameter->getName());
        }
        if ($typeName === 'array') {
            if (! is_array($value)) {
                throw self::invalidParam($parameter->getName());
            }

            return $value;
        }

        if (enum_exists($typeName)) {
            $enum = new ReflectionEnum($typeName);
            if ($enum->isBacked() && (is_string($value) || is_int($value))) {
                $backed = is_a($typeName, \BackedEnum::class, true) ? $typeName::tryFrom($value) : null;
                if ($backed !== null) {
                    return $backed;
                }
            }
            throw self::invalidParam($parameter->getName());
        }

        if (class_exists($typeName)) {
            if (is_object($value) && is_a($value, $typeName)) {
                return $value;
            }
            if (is_string($value) && method_exists($typeName, 'fromString')) {
                try {
                    return $typeName::fromString($value);
                } catch (Throwable $error) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'protocol.validation_failed',
                        detail: sprintf('Invalid value for "%s".', $parameter->getName()),
                        retryable: false,
                        httpStatusOverride: 422,
                        previous: $error,
                    );
                }
            }
        }

        return $value;
    }

    private static function invalidParam(string $name): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'protocol.validation_failed',
            detail: sprintf('Invalid type for parameter "%s".', $name),
            retryable: false,
            httpStatusOverride: 422,
        );
    }

    private static function toSnake(string $camel): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $camel));
    }

    private static function toCamel(string $snake): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $snake))));
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \JsonSerializable) {
            return self::normalizeValue($value->jsonSerialize());
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeValue($v);
            }

            return $out;
        }
        if (is_object($value)) {
            $out = [];
            foreach (get_object_vars($value) as $prop => $propValue) {
                $out[self::toSnake((string) $prop)] = self::normalizeValue($propValue);
            }

            return $out;
        }

        return $value;
    }
}
