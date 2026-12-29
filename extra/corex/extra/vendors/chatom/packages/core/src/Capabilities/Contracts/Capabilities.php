<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Contracts;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface Capabilities
{
    /** @param  Capability|string  $capability  a core capability or a plugin capability id */
    public function enabled(SpaceId $space, Capability|string $capability): bool;

    public function requireEnabled(SpaceId $space, Capability|string $capability): void;
}
