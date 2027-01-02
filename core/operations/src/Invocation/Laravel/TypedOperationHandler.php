<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Laravel;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\OperationSignature;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use ReflectionMethod;
use ReflectionNamedType;

/** Calls `handle()` of a typed operation with validated input, the caller and container services. */
#[Spi(kind: SpiKind::Call, since: '2.0.0')]
final readonly class TypedOperationHandler implements OperationHandler
{
    private function __construct(
        private Container $container,
        private object $operation,
        private OperationSignature $signature,
    ) {}

    /** @param class-string $class */
    public static function resolve(Container $container, string $class): mixed
    {
        $handler = $container->make($class);

        return is_object($handler) && OperationSignature::supports($class)
            ? new self($container, $handler, OperationSignature::of($class))
            : $handler;
    }

    public function inner(): object
    {
        return $this->operation;
    }

    public function handle(RequestContext $context, array $input, array $parameters): array
    {
        /** @var array<string, mixed> $properties */
        $properties = is_array($this->signature->schema['properties'] ?? null)
            ? $this->signature->schema['properties']
            : [];
        $arguments = array_intersect_key($parameters + $input, $properties);
        foreach ($this->signature->scalars as $name => $scalarType) {
            if (! array_key_exists($name, $arguments) || $arguments[$name] === null) {
                continue;
            }
            $value = $arguments[$name];
            if (($scalarType === 'int' || $scalarType === 'float') && is_bool($value)) {
                throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Input validation failed.', path: '/'.$name);
            }
            if (! is_string($value)) {
                if ($scalarType === 'int' && is_float($value) && is_finite($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) {
                    $arguments[$name] = (int) $value;
                }

                continue;
            }
            $arguments[$name] = match ($scalarType) {
                'int' => is_numeric($value) ? (int) $value : throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Input validation failed.', path: '/'.$name),
                'float' => is_numeric($value) ? (float) $value : throw new ApiError(errorCode: OperationsErrorCode::ValidationFailed, status: 422, message: 'Input validation failed.', path: '/'.$name),
                'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            };
        }
        foreach ($this->signature->enums as $name => $enum) {
            if (! isset($arguments[$name])) {
                continue;
            }
            $value = $arguments[$name];
            if (is_int($value) || is_string($value)) {
                $arguments[$name] = $enum::from($value);
            }
        }

        // Bind trusted context and principal by parameter name so repeated types are not consumed once.
        $principal = $context->principal();
        foreach (new ReflectionMethod($this->operation, 'handle')->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            $typeName = $type->getName();
            if ($typeName === Principal::class) {
                $arguments[$parameter->getName()] = $principal;
            } elseif ($typeName === RequestContext::class || (is_subclass_of($typeName, RequestContext::class) && $context instanceof $typeName)) {
                $arguments[$parameter->getName()] = $context;
            }
        }

        $handle = [$this->operation, 'handle'];
        $result = $this->container->call(is_callable($handle) ? $handle : throw new LogicException('The operation is not callable.'), $arguments);

        return is_array($result) ? $result : throw new LogicException('An operation must return an array.');
    }
}
