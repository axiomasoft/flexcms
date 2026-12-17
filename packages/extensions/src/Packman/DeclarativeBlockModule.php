<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Packman;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class DeclarativeBlockModule extends ModuleDefinition
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(HandlerPolicy::MODULE)->title('Declarative notice')->tablePrefix('ext');
    }
}
