<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use FlexCMS\MediaPublication\MediaPublicationModule;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public function sets(): array
    {
        return [new SchemaSet(MediaPublicationModule::PACKAGE, 'tenant', SchemaScope::Tenant,
            dirname(__DIR__, 2).'/database/migrations', 1, ['pgsql'], SchemaLifecycle::Module,
            prerequisiteSets: ['flexcms/sites:tenant', 'axiomasoft/corex-media:tenant'])];
    }
}
