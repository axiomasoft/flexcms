<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Entities;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Exceptions\Entities\RegistryFrozen;

/**
 * Writable extension of {@see EntityRegistry} populated during application boot before sealing.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface MutableEntityRegistry extends EntityRegistry
{
    /**
     * @throws RegistryFrozen
     */
    public function register(EntityDefinition $definition): void;

    public function freeze(): void;
}
