<?php

declare(strict_types=1);

namespace FlexStore\Core;

use FlexCMS\Foundation\Modules\Contracts\WithPermissions;
use FlexStore\Core\Filament\StoreCorePanelContribution;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class StoreCoreModule extends ModuleDefinition implements WithPanels, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexstore/store-core';

    public const string TABLE_PREFIX = 'str';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Store Core')
            ->description('Independent commerce core over Commerz with zero FlexCMS coupling')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'store.catalog',
            'store.orders',
            'store.preview',
        ];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [StoreCorePanelContribution::class];
    }
}
