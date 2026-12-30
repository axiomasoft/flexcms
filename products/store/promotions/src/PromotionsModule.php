<?php

declare(strict_types=1);

namespace FlexStore\Promotions;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class PromotionsModule extends ModuleDefinition
{
    public const string NAME = 'flexstore/store-promotions';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store Promotions')
            ->description('Optional promotions and coupons addon over axiomasoft/commerz-promotions');
    }
}
