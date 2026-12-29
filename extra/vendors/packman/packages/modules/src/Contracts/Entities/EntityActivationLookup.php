<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Entities;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ContextScopeInterface;

/**
 * Optional capability interface for {@see EntityRegistry} implementations supporting O(1)
 * single-entity activation checks without materializing the full active entity list.
 */
#[Spi(kind: SpiKind::Call, since: '1.1')]
interface EntityActivationLookup extends EntityRegistry
{
    public function isEntityActive(string $handle, ContextScopeInterface $ctx): bool;
}
