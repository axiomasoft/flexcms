<?php

declare(strict_types=1);

namespace Packman\Config\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Exceptions\InvalidConfiguration;

/** Resolves the implementation selected by configuration and enforces the contract it was selected for. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ConfiguredImplementation
{
    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @param  class-string<T>  $implementation
     * @return T
     */
    public static function resolve(Application $app, string $contract, string $implementation): object
    {
        if (! $app->bound($implementation) && (! class_exists($implementation) || ! is_a($implementation, $contract, true))) {
            throw new InvalidConfiguration([$implementation.': must implement '.$contract]);
        }

        $resolved = $app->make($implementation);

        if (! $resolved instanceof $contract) {
            throw new InvalidConfiguration([$implementation.': must implement '.$contract]);
        }

        return $resolved;
    }
}
