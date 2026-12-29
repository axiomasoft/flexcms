<?php

declare(strict_types=1);

namespace Packman\Filament\Internal\Reflection;

use Packman\Attributes\Internal;
use ReflectionClass;
use ReflectionMethod;

/**
 * Caches recursive trait membership and un-overridden trait method origins per loaded class.
 */
#[Internal]
final class ClassTraits
{
    /** @var array<class-string, array<string, string>> */
    private static array $uses = [];

    /** @var array<class-string, array<class-string, array<string, bool>>> */
    private static array $methods = [];

    /**
     * @param  object|class-string  $class
     */
    public static function has(object|string $class, string $trait): bool
    {
        $name = is_object($class) ? $class::class : $class;

        return isset((self::$uses[$name] ??= class_uses_recursive($name))[$trait]);
    }

    /**
     * @param  object|class-string  $class
     * @param  class-string  $trait
     * @param  list<string>  $methods
     */
    public static function keepsMethods(object|string $class, string $trait, array $methods): bool
    {
        if (! self::has($class, $trait)) {
            return false;
        }

        $name = is_object($class) ? $class::class : $class;

        foreach ($methods as $method) {
            if (! (self::$methods[$name][$trait][$method] ??= new ReflectionMethod($name, $method)->getFileName() === new ReflectionClass($trait)->getFileName())) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verifies that none of the listed methods were overridden below the expected declaring class.
     *
     * @param  object|class-string  $class
     * @param  class-string  $declaringClass
     * @param  list<string>  $methods
     */
    public static function keepsDeclaredMethods(object|string $class, string $declaringClass, array $methods): bool
    {
        $name = is_object($class) ? $class::class : $class;

        foreach ($methods as $method) {
            if (! method_exists($declaringClass, $method)) {
                continue;
            }

            if (! (self::$methods[$name][$declaringClass][$method] ??= new ReflectionMethod($name, $method)->getDeclaringClass()->getName() === $declaringClass)) {
                return false;
            }
        }

        return true;
    }
}
