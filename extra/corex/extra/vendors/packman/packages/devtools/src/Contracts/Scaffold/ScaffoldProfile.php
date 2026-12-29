<?php

declare(strict_types=1);

namespace Packman\DevTools\Contracts\Scaffold;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\DevTools\Scaffold\GeneratedFile;
use Packman\DevTools\Scaffold\Place;
use Packman\DevTools\Scaffold\ProfileDescriptor;
use Packman\DevTools\Scaffold\StubStore;

/**
 * Extension contract allowing downstream monorepos to register custom package scaffold profiles.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface ScaffoldProfile
{
    public function descriptor(): ProfileDescriptor;

    /**
     * @param  array<string, string>  $variables
     * @return list<GeneratedFile>
     */
    public function files(
        Place $place,
        StubStore $stubs,
        array $variables,
        bool $overwrite = false,
        bool $minimal = false,
    ): array;
}
