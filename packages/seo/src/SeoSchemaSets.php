<?php

declare(strict_types=1);

namespace FlexCMS\Seo;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final readonly class SeoSchemaSets implements SchemaSetProvider
{
    public const string PACKAGE = 'flexcms/seo';

    public const string TENANT_SET_ID = 'flexcms/seo:tenant';

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: self::PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: __DIR__.'/../database/migrations',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['flexcms/site:tenant'],
            ),
        ];
    }
}
