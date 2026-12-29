<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Sources;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in capability for a source that binds to the id of the panel it is attached to.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PanelAwareSource extends Source
{
    public function bindPanel(string $panel): void;
}
