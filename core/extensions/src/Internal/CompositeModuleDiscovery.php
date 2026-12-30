<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Internal;

use FlexCMS\Extensions\ExtensionsModule;
use FlexCMS\Extensions\Packman\DeclarativeBlockModule;
use Packman\Modules\Contracts\Definition\ModuleDiscovery;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final readonly class CompositeModuleDiscovery implements ModuleDiscovery
{
    public function __construct(private ModuleDiscovery $modules) {}

    /** @return list<ModuleManifest> */
    public function discover(): array
    {
        $manifests = $this->modules->discover();
        $seen = [];
        foreach ($manifests as $manifest) {
            $seen[$manifest->composerName] = true;
        }
        foreach ([(new ExtensionsModule)->manifest(), (new DeclarativeBlockModule)->manifest()] as $extra) {
            if (! isset($seen[$extra->composerName])) {
                $manifests[] = $extra;
            }
        }

        return $manifests;
    }
}
