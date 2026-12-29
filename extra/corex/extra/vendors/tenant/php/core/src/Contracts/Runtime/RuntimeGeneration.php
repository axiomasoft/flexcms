<?php

declare(strict_types=1);

namespace Tenant\Contracts\Runtime;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Optional monotonic transition counter for detecting same-context frame leaks or transient switches. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface RuntimeGeneration
{
    public function generation(): int;
}
