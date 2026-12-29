<?php

declare(strict_types=1);

namespace Chatom\Spaces\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Static Eloquent entry points on an abstract base resolve the configured
 * concrete model. A concrete subclass keeps ordinary `new static` behaviour.
 *
 * @mixin Model
 *
 * @phpstan-require-extends Model
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait ResolvesConfiguredModel
{
    /**
     * @return class-string
     */
    abstract protected static function configuredModelClass(): string;

    /** @return Builder<static> */
    public static function query(): Builder
    {
        $class = static::concreteModelClass();

        return $class === static::class ? (new $class)->newQuery() : $class::query();
    }

    /** @return Builder<static> */
    public static function on(mixed $connection = null): Builder
    {
        $class = static::concreteModelClass();

        return $class === static::class ? (new $class)->setConnection($connection)->newQuery() : $class::on($connection);
    }

    /**
     * @param  array<mixed, mixed>|object|int|string  $ids  Eloquent collection objects and ID forms, including extra positional IDs.
     */
    public static function destroy(mixed $ids): int
    {
        $class = static::concreteModelClass();
        $arguments = func_get_args();

        $count = $class === static::class
            ? parent::destroy(is_array($ids) || $ids instanceof Collection ? $ids : $arguments)
            : forward_static_call_array([$class, 'destroy'], $arguments);

        if (! is_int($count)) {
            throw new LogicException('Model destroy() must return a count.');
        }

        return $count;
    }

    /** @param array<mixed, mixed> $parameters */
    public static function __callStatic($method, $parameters)
    {
        $class = static::concreteModelClass();

        return $class === static::class
            ? parent::__callStatic($method, $parameters)
            : self::forwardConfiguredCall($class, $method, $parameters);
    }

    /** @param class-string $class
     * @param  array<mixed, mixed>  $parameters
     */
    private static function forwardConfiguredCall(string $class, string $method, array $parameters): mixed
    {
        $callable = [$class, $method];

        if (! is_callable($callable)) {
            throw new LogicException('Configured model method is not callable.');
        }

        return forward_static_call_array($callable, $parameters);
    }

    /**
     * @return class-string<static>
     */
    protected static function concreteModelClass(): string
    {
        if (static::class !== self::class) {
            return static::class;
        }

        $class = static::configuredModelClass();

        self::assertConfiguredModel($class);

        return $class;
    }

    /**
     * @param  class-string  $class
     *
     * @phpstan-assert class-string<static> $class
     */
    private static function assertConfiguredModel(string $class): void
    {
        if (! is_a($class, static::class, true) || $class === static::class) {
            throw new LogicException(static::class.' is abstract; configure a concrete subclass.');
        }
    }
}
