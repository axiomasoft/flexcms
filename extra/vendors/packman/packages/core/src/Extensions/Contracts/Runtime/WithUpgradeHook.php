<?php

declare(strict_types=1);

namespace Packman\Extensions\Contracts\Runtime;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WithUpgradeHook
{
    /** @return class-string|null */
    public function onUpgradeHook(): ?string;
}
