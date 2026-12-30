<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge;

use FlexCMS\Foundation\Modules\Contracts\WithBlocks;
use FlexStore\CmsBridge\Blocks\OfferGrid\Definition as OfferGridDefinition;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class StoreCmsBridgeModule extends ModuleDefinition implements WithBlocks
{
    public const string NAME = 'flexstore/cms-bridge';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store CMS Bridge')
            ->description('Connects FlexStore Core with FlexCMS publication, blocks, setup, and health probes')
            ->components([OfferGridDefinition::class]);
    }

    /** @return list<array{key: string, definition: class-string, variants: list<string>}> */
    public function blocks(): array
    {
        return [
            [
                'key' => 'store.offer-grid',
                'definition' => OfferGridDefinition::class,
                'variants' => ['default', 'compact'],
            ],
        ];
    }
}
