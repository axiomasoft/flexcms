<?php

declare(strict_types=1);

namespace Chatom\Support\Internal;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Stringable;
use UnexpectedValueException;

/** Validates untyped framework values before they enter typed core data. */
#[Internal]
final class Values
{
    /** @return array<string, int> */
    public static function integers(mixed $value): array
    {
        $result = [];
        foreach (self::record($value) as $key => $count) {
            $result[$key] = self::integer($count);
        }

        return $result;
    }

    public static function string(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a scalar or stringable value, got '.get_debug_type($value).'.');
    }

    public static function integer(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Expected a scalar integer value, got '.get_debug_type($value).'.');
    }

    /** @return array<string, mixed> */
    public static function record(mixed $value): array
    {
        if (! is_array($value)) {
            throw new UnexpectedValueException('Expected a record, got '.get_debug_type($value).'.');
        }

        $record = [];
        foreach ($value as $key => $item) {
            $record[(string) $key] = $item;
        }

        return $record;
    }

    public static function model(mixed $value): Model
    {
        if (! $value instanceof Model) {
            throw new UnexpectedValueException('Expected a model, got '.get_debug_type($value).'.');
        }

        return $value;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        return array_map(self::string(...), array_values((array) $value));
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @param  array<string, mixed>  $parameters
     * @return T
     */
    public static function makeAs(Container $container, string $class, string $contract, array $parameters = []): object
    {
        $instance = $container->make($class, $parameters);

        if (! $instance instanceof $contract) {
            throw new UnexpectedValueException('Container binding for '.$class.' must implement '.$contract.'.');
        }

        return $instance;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $parameters
     * @return T
     */
    public static function make(Container $container, string $class, array $parameters = []): object
    {
        $instance = $container->make($class, $parameters);

        if (! $instance instanceof $class) {
            throw new UnexpectedValueException('Container binding for '.$class.' returned '.get_debug_type($instance).'.');
        }

        return $instance;
    }
}
