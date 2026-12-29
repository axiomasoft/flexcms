<?php

declare(strict_types=1);

namespace Chatom\Spaces\Testing;

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SpaceTesting
{
    public static function register(SpaceRegistryView $registry, Space $space): SpaceRegistryView
    {
        $next = new SpaceRegistry([...$registry->all(), $space->getId() => $space]);
        app()->instance(SpaceRegistry::class, $next);

        return $next;
    }
}
