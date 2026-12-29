<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public function sets(): array
    {
        return [new SchemaSet(
            'flexcms/extensions',
            'tenant',
            SchemaScope::Tenant,
            __DIR__.'/../database/migrations',
            1,
            ['pgsql'],
            SchemaLifecycle::Module,
            prerequisiteSets: ['flexcms/site:tenant'],
        )];
    }
}
