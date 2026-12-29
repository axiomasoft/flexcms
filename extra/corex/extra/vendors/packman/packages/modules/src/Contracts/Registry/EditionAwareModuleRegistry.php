<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Registry;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ContextScopeInterface;

/**
 * Optional capability interface for {@see ModuleRegistry} implementations that expose the active
 * edition of a module within a given scope.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface EditionAwareModuleRegistry
{
    public function editionFor(string $name, ContextScopeInterface $ctx): ?string;
}
