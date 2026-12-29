<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Lifecycle;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Data\Lifecycle\ModuleRuntimeContext;

/**
 * Module-authored step run on upgrade. MUST be idempotent — a retry
 * after a failed upgrade re-runs it.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface UpgradeHook
{
    public function __invoke(ModuleRuntimeContext $ctx): void;
}
