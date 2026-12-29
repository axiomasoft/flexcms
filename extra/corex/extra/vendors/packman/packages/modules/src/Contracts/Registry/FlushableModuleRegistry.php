<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Registry;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional capability interface for {@see ModuleRegistry} implementations that hold per-process
 * projections flushed between queued jobs or long-lived worker requests.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface FlushableModuleRegistry
{
    public function flush(): void;
}
