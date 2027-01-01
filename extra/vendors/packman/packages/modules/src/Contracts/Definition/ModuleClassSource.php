<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Definition;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A host that already inventories modules can provide the complete, ordered class list.
 * Packman retains responsibility for validating definitions and hydrating their facets.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ModuleClassSource
{
    /** @return list<class-string<ModuleDefinition>> */
    public function moduleClasses(): array;
}
