<?php

declare(strict_types=1);

namespace Packman\Panels\Contracts\Registry;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Capability interface for {@see PanelRegistry} implementations that compile and freeze
 * registered panels once application boot finishes.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface FreezablePanelRegistry
{
    public function freeze(): void;
}
