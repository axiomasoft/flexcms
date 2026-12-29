<?php

declare(strict_types=1);

namespace FlexChat;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public const string SET_ID = 'flexchat/chat:tenant';

    public const int VERSION = 1;

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: ChatModule::NAME,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: __DIR__.'/../database/migrations',
                version: self::VERSION,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['flexcms/site:tenant'],
            ),
        ];
    }
}
