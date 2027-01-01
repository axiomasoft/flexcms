<?php

declare(strict_types=1);

namespace AzGuard\Policies\Internal;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;

/** Binds operation inputs by name before service DI; never asks DI to invent a reserved model. */
#[Internal]
final readonly class RuntimeInvoker
{
    public function __construct(private Container $container) {}

    /**
     * @param  callable(mixed...): mixed  $callback
     * @param  array<string,mixed>  $inputs
     */
    public function invoke(callable $callback, array $inputs): mixed
    {
        $descriptors = self::describe($callback);
        $named = [];
        $positional = [];
        $used = [];
        $needsDi = false;
        $hasUser = array_key_exists('user', $inputs);
        $hasResource = array_key_exists('resource', $inputs);
        $before = array_key_exists('ability', $inputs) && $hasUser;
        $resourcePosition = $before ? 2 : 1;
        $policyInputs = $hasResource || $before;
        $inputKeys = null;

        foreach ($descriptors as $position => $param) {
            if ($param['variadic']) {
                $needsDi = true;
            }

            $name = $param['name'];
            $type = $param['type'];
            $slot = array_key_exists($name, $inputs) ? $name : null;

            if ($policyInputs && $hasUser && (in_array($slot, [null, 'user', 'resource'], true))) {
                if ($position === 0) {
                    $slot = 'user';
                } elseif ($before && $position === 1) {
                    $slot = 'ability';
                } elseif ($position === $resourcePosition && $hasResource
                    && ($slot !== null || $this->accepts($type, $inputs['resource']) || $param['is_model']
                        || ($param['is_string'] && isset($inputs['resourceClass'])))) {
                    $slot = 'resource';
                }
            } elseif ($slot === null) {
                $candidates = [];
                foreach ($inputs as $key => $value) {
                    if (! isset($used[$key]) && $value !== null && $type !== null && $this->accepts($type, $value)) {
                        $candidates[] = $key;
                    }
                }

                if (count($candidates) > 1) {
                    throw new RuntimeException('Ambiguous runtime input for '.$name.'.');
                }
                $slot = $candidates[0] ?? null;

                if ($slot === null && $type === null) {
                    $inputKeys ??= array_keys($inputs);
                    $slot = $inputKeys[$position] ?? null;
                }
            }

            if ($slot === null) {
                if ($param['is_model']) {
                    throw new RuntimeException('No runtime model supplied for '.$name.'.');
                }
                $needsDi = true;

                continue;
            }
            $value = $inputs[$slot];

            if ($slot === 'resource' && $value === null && isset($inputs['resourceClass']) && $param['is_string']) {
                $value = $inputs['resourceClass'];
            }

            if (! $this->accepts($type, $value)) {
                if ($value === null && $param['has_default']) {
                    $value = $param['parameter']->getDefaultValue();
                } else {
                    throw new RuntimeException('Missing or incompatible runtime input '.$slot.' for '.$name.'.');
                }
            }

            $named[$name] = $value;
            $positional[] = $value;
            $used[$slot] = true;
        }

        if (! $needsDi) {
            return $callback(...$positional);
        }

        return $this->container->call(Closure::fromCallable($callback), $named);
    }

    /**
     * Cache unbound declaration metadata only. Reflecting a bound closure would retain its policy instance across
     * requests in a long-lived worker. Closures and magic methods are reflected only for this invocation.
     *
     * @param  callable(mixed...): mixed  $callback
     * @return list<array{name: string, type: ?ReflectionType, is_model: bool, is_string: bool, has_default: bool, parameter: ReflectionParameter, variadic: bool}>
     */
    private static function describe(callable $callback): array
    {
        $target = null;
        $method = null;

        if (is_array($callback)) {
            $target = is_object($callback[0]) ? $callback[0]::class : $callback[0];
            $method = $callback[1];
        } elseif (is_string($callback) && str_contains($callback, '::')) {
            [$target, $method] = explode('::', $callback, 2);
        } elseif (is_object($callback) && ! $callback instanceof Closure) {
            $target = $callback::class;
            $method = '__invoke';
        }

        /** @var array<string, list<array{name: string, type: ?ReflectionType, is_model: bool, is_string: bool, has_default: bool, parameter: ReflectionParameter, variadic: bool}>> $descriptors */
        static $descriptors = [];

        if ($target !== null && method_exists($target, $method)) {
            $key = $target.'::'.$method;

            if (isset($descriptors[$key])) {
                return $descriptors[$key];
            }
            $reflection = new ReflectionMethod($target, $method);

            if ($reflection->isPublic()) {
                return $descriptors[$key] = self::compileParameters($reflection->getParameters());
            }
        }

        if (is_string($callback) && ! str_contains($callback, '::')) {
            return $descriptors[$callback] ??= self::compileParameters(new ReflectionFunction($callback)->getParameters());
        }

        return self::compileParameters(new ReflectionFunction(Closure::fromCallable($callback))->getParameters());
    }

    /**
     * @param  list<ReflectionParameter>  $parameters
     * @return list<array{name: string, type: ?ReflectionType, is_model: bool, is_string: bool, has_default: bool, parameter: ReflectionParameter, variadic: bool}>
     */
    private static function compileParameters(array $parameters): array
    {
        $compiled = [];

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            $compiled[] = [
                'name' => $parameter->getName(),
                'type' => $type,
                'is_model' => self::isModelType($type),
                'is_string' => self::isStringType($type),
                'has_default' => $parameter->isDefaultValueAvailable(),
                // The default is evaluated at the call: `new` in an initializer must not outlive one invocation.
                'parameter' => $parameter,
                'variadic' => $parameter->isVariadic(),
            ];
        }

        return $compiled;
    }

    private function accepts(?ReflectionType $type, mixed $value): bool
    {
        if ($type === null) {
            return true;
        }

        if ($value === null) {
            return $type->allowsNull();
        }

        if ($type instanceof ReflectionUnionType) {
            return array_any($type->getTypes(), fn (ReflectionNamedType|ReflectionIntersectionType $part): bool => $this->accepts($part, $value));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return array_all($type->getTypes(), fn (ReflectionType $part): bool => $this->accepts($part, $value));
        }

        if (! $type instanceof ReflectionNamedType) {
            return false;
        }
        $name = $type->getName();

        if (! $type->isBuiltin()) {
            return $value instanceof $name;
        }

        return match ($name) {
            'mixed' => true,'object' => is_object($value),'string' => is_string($value),'int' => is_int($value),'float' => is_float($value) || is_int($value),
            'bool' => is_bool($value),'true' => $value === true,'false' => $value === false,'array' => is_array($value),'iterable' => is_iterable($value),'callable' => is_callable($value), default => false,
        };
    }

    private static function isModelType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $part) {
                if (self::isModelType($part)) {
                    return true;
                }
            }
        }

        return $type instanceof ReflectionNamedType && is_a($type->getName(), Model::class, true);
    }

    private static function isStringType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $part) {
                if (self::isStringType($part)) {
                    return true;
                }
            }
        }

        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }
}
