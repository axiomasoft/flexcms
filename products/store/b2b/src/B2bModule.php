<?php

declare(strict_types=1);

namespace FlexStore\B2b;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class B2bModule extends ModuleDefinition
{
    public const string NAME = 'flexstore/store-b2b';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store B2B')
            ->description('Optional B2B quotes and accounts addon over axiomasoft/commerz-b2b');
    }
}
