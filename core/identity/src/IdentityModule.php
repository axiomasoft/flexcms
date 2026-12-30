<?php

declare(strict_types=1);

namespace FlexCMS\Identity;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class IdentityModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/identity';

    public const string TABLE_PREFIX = 'idn';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Identity')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [IdentitySchemaSets::class];
    }
}
