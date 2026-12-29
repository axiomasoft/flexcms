<?php

declare(strict_types=1);

namespace Packman\Config\Internal;

use BackedEnum;
use Closure;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;
use ReflectionClass;
use ReflectionProperty;

/**
 * Lossless object graph <-> array-of-scalars codec for definitions caching.
 * Encodable objects store all instance properties via promoted constructor parameters.
 */
#[Internal]
final readonly class DefinitionsCodec
{
    private const string OBJECT = '@c';

    private const string ENUM = '@e';

    private const string ARRAY = '@a';

    /**
     * @param  list<string>|null  $allowedNamespaces
     */
    public function __construct(
        private ?array $allowedNamespaces = null,
    ) {}

    public function encode(mixed $value, string $path = 'definitions'): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return [self::ENUM => $value::class, 'v' => $value->value];
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->encode($item, "{$path}.{$key}");
            }

            return [self::ARRAY => $out];
        }

        if ($value instanceof Closure) {
            throw new LogicException("{$path}: cannot cache a value of type Closure.");
        }

        if ($value instanceof SecretRef) {
            throw new LogicException("{$path}: SecretRef must not be cached.");
        }

        if (is_object($value)) {
            $args = [];
            foreach ($this->promoted($value::class, $path) as $name => $property) {
                $args[$name] = $this->encode($property->getValue($value), "{$path}.{$name}");
            }

            return [self::OBJECT => $value::class, 'a' => $args];
        }

        throw new LogicException("{$path}: cannot cache a value of type ".get_debug_type($value).'.');
    }

    public function decode(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_key_exists(self::ENUM, $value)) {
            $enum = $value[self::ENUM];
            $backing = $value['v'] ?? null;

            if (! is_string($enum) || ! is_a($enum, BackedEnum::class, true) || (! is_string($backing) && ! is_int($backing))) {
                throw new LogicException('Invalid cached enum envelope.');
            }

            return $enum::from($backing);
        }

        if (array_key_exists(self::ARRAY, $value)) {
            if (! is_array($value[self::ARRAY])) {
                throw new LogicException('Invalid cached array envelope.');
            }

            return array_map($this->decode(...), $value[self::ARRAY]);
        }

        $class = $value[self::OBJECT] ?? null;
        $encodedArgs = $value['a'] ?? null;

        if (! is_string($class) || ! class_exists($class) || ! is_array($encodedArgs)) {
            throw new LogicException('Invalid cached object envelope.');
        }

        if (is_a($class, SecretRef::class, true) || is_a($class, Closure::class, true)) {
            throw new LogicException("Refusing to decode disallowed class {$class}.");
        }

        if ($this->allowedNamespaces !== null && ! array_any($this->allowedNamespaces, static fn (string $prefix): bool => str_starts_with($class, $prefix))) {
            throw new LogicException("Refusing to decode class outside allowed namespaces: {$class}.");
        }

        /** @var array<class-string, ReflectionClass<object>> $reflections */
        static $reflections = [];
        $reflection = $reflections[$class] ??= new ReflectionClass($class);

        if (! $reflection->isUserDefined() || ! $reflection->isInstantiable() || $reflection->isEnum()) {
            throw new LogicException("Refusing to decode non-instantiable or internal class {$class}.");
        }

        $promoted = $this->promoted($class, 'definitions');

        /** @var array<string, mixed> $decodedArgs */
        $decodedArgs = [];

        foreach ($encodedArgs as $argName => $argValue) {
            if (! is_string($argName) || ! array_key_exists($argName, $promoted)) {
                throw new LogicException("Unexpected constructor argument for cached class {$class}.");
            }

            $decodedArgs[$argName] = $this->decode($argValue);
        }

        return new $class(...$decodedArgs);
    }

    /**
     * @param  class-string  $class
     * @return array<string, ReflectionProperty>
     */
    private function promoted(string $class, string $path): array
    {
        /** @var array<class-string, array<string, ReflectionProperty>> $cache */
        static $cache = [];

        if (isset($cache[$class])) {
            return $cache[$class];
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $promoted = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            if (! $parameter->isPromoted()) {
                throw new LogicException("{$path}: {$class}::__construct() parameter \${$parameter->getName()} is not promoted; the object cannot be cached.");
            }
            $promoted[$parameter->getName()] = $reflection->getProperty($parameter->getName());
        }
        foreach ($reflection->getProperties() as $property) {
            if (! $property->isStatic() && ! array_key_exists($property->getName(), $promoted)) {
                throw new LogicException("{$path}: {$class}::\${$property->getName()} is not a constructor parameter; the object cannot be cached.");
            }
        }

        return $cache[$class] = $promoted;
    }
}
