<?php

declare(strict_types=1);

namespace FlexCMS\Bundle;

use FlexCMS\Foundation\Modules\Contracts\WithPermissions;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class BundleModule extends ModuleDefinition implements WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/bundle';

    public const string PREFIX = 'bnd';

    public const string SET_ID = 'flexcms/bundle:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('SiteBundle')
            ->description('Portable graph SiteBundle v2 export/import and catalog product sink contract')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [BundleSchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'bundle.export',
            'bundle.import',
            'bundle.jobs.read',
        ];
    }
}
