<?php

declare(strict_types=1);

namespace AzGuard\Filament\Contracts;

use AzGuard\Filament\ResourceAbilities;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Additional actions of one resource. Keep the declaration independent of the current request and user. */
#[Spi(kind: SpiKind::Implement, since: '2.1')]
interface DeclaresResourceAbilities
{
    public static function azGuardAbilities(): ResourceAbilities;
}
