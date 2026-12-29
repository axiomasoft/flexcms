<?php

declare(strict_types=1);

namespace Chatom\Http;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Implemented by an owner's compiled config settings to explicitly choose custom HTTP. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RouteDependencyProfile
{
    public function requiresEndpointGroups(): bool;
}
