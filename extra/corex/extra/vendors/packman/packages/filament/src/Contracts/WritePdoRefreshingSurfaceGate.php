<?php

declare(strict_types=1);

namespace Packman\Filament\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Capability interface for {@see FilamentSurfaceGate} implementations that refresh target
 * Eloquent records against the write PDO before evaluating resource authorization.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface WritePdoRefreshingSurfaceGate extends FilamentSurfaceGate {}
