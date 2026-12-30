<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Internal;

use FlexCMS\Dam\Contracts\ConversionDriver;
use FlexCMS\Dam\Exceptions\MediaOperationConflict;
use Packman\Attributes\Internal;

#[Internal]
final class ConversionProfiles
{
    /** @var array<string, ConversionDriver> */
    private array $drivers = [];

    /** @param iterable<ConversionDriver> $drivers */
    public function __construct(iterable $drivers)
    {
        foreach ($drivers as $driver) {
            $key = $driver->profile()->key;

            if (isset($this->drivers[$key])) {
                throw new MediaOperationConflict("Duplicate conversion profile [{$key}].");
            }
            $this->drivers[$key] = $driver;
        }
    }

    public function driver(string $profile): ?ConversionDriver
    {
        return $this->drivers[$profile] ?? null;
    }

    public function digest(ConversionDriver $driver): string
    {
        return $driver->profile()->digest($driver::class);
    }
}
