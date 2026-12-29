<?php

declare(strict_types=1);

namespace Chatom\Plugins\Contracts;

use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Domain-specific Chatom declarations contributed by a Packman ExtensionPlugin.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ChatomExtension
{
    public function contribute(PluginRegistrar $registrar): void;
}
