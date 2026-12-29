<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Builds the `flysystem` storage driver. */
#[Internal]
final class FlysystemDriverFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(FlysystemStorageDriver::class);
    }
}
