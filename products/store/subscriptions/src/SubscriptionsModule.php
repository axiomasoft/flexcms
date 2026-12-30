<?php

declare(strict_types=1);

namespace FlexStore\Subscriptions;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SubscriptionsModule extends ModuleDefinition
{
    public const string NAME = 'flexstore/store-subscriptions';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store Subscriptions')
            ->description('Optional recurring subscriptions addon over axiomasoft/commerz-subscriptions');
    }
}
