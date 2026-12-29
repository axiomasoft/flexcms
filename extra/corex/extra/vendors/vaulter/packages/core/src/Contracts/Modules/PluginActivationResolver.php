<?php

declare(strict_types=1);

namespace Vaulter\Contracts\Modules;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional host SPI to resolve per-tenant plugin/module activation overrides.
 * Return null to fall back to the host's static configuration or kernel graph.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PluginActivationResolver
{
    public function isEnabled(string $pluginId, int|string|null $tenantId): ?bool;
}
