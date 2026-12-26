<?php

declare(strict_types=1);

namespace Studio\Pickup;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Studio\Pickup\Schema\PickupSchemaSets;

final class PickupModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'studio/pickup';

    public const string PREFIX = 'cst';

    public const string SET_ID = 'studio/pickup:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Пункты выдачи')
            ->description('Публичные сведения о пунктах, подготовленные редактором')
            ->tablePrefix($this->tablePrefix())
            ->components([PickupDefinition::class]);
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [PickupSchemaSets::class];
    }
}
