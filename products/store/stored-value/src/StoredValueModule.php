<?php

declare(strict_types=1);

namespace FlexStore\StoredValue;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class StoredValueModule extends ModuleDefinition
{
    public const string NAME = 'flexstore/store-stored-value';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store Stored Value')
            ->description('Optional gift cards and store credit addon over axiomasoft/commerz-stored-value');
    }
}
