<?php

declare(strict_types=1);

namespace Chatom\Spaces\Testing;

use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Compatible view of registry objects returned by the shipped fixture helpers. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SpaceRegistryView
{
    public function get(string $name): Space;

    public function has(string $name): bool;

    /** @return array<string, Space> */
    public function all(): array;

    public function default(): Space;
}
