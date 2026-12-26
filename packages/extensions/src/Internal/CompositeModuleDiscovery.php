<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Internal;

use FlexCMS\Extensions\Packman\DeclarativeBlockModule;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final readonly class CompositeModuleDiscovery implements ModuleDiscovery
{
    public function __construct(private ModuleDiscovery $modules) {}

    /** @return list<ModuleManifest> */
    public function discover(): array
    {
        return [...$this->modules->discover(), (new DeclarativeBlockModule)->manifest()];
    }
}
