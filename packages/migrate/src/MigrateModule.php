<?php

declare(strict_types=1);

namespace FlexCMS\Migrate;

use FlexCMS\Foundation\Modules\Contracts\WithPermissions;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class MigrateModule extends ModuleDefinition implements WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/migrate';

    public const string PREFIX = 'mig';

    public const string SET_ID = 'flexcms/migrate:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Миграция')
            ->description('Графовый перенос SiteBundle v2 и возобновляемые импортёры WordPress WXR, Bitrix и 1C CommerceML')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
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
            'migrate.export',
            'migrate.import',
            'migrate.jobs.read',
        ];
    }
}
