<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public const string SET_ID = 'flexcms/chat:tenant';

    public function sets(): array
    {
        return [
            new SchemaSet(
                package: ChatModule::NAME,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: dirname(__DIR__).'/database/migrations',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['flexcms/sites:tenant'],
            ),
        ];
    }
}
