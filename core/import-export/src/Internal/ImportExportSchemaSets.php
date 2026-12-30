<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Internal;

use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaScope;

/** @internal */
#[Internal]
final readonly class ImportExportSchemaSets implements SchemaSetProvider
{
    public function sets(): array
    {
        $root = dirname(__DIR__, 2).'/database/migrations';

        return [
            new SchemaSet(package: 'flexcms/import-export', name: 'tenant', scope: SchemaScope::Tenant, path: $root.'/tenant', version: 3, drivers: ['pgsql', 'sqlite']),
        ];
    }
}
