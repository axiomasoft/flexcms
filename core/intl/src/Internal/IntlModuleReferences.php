<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Contracts\ModuleTableReferences;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Data\ReferenceCursor;
use FlexCMS\Foundation\Foundation\Data\ReferencePage;
use FlexCMS\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class IntlModuleReferences implements ModuleTableReferences
{
    public function __construct(private DatabaseManager $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/intl';
    }

    public function moduleTables(): array
    {
        return [
            'intl_rate_snapshots', 'intl_rate_batches', 'intl_rate_current', 'intl_reference_datasets',
            'intl_reference_records', 'intl_reference_aliases', 'intl_reference_current',
        ];
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->connection();
        $this->current->assert(scope: $scope, connection: $tenant);

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'intl_rate_snapshots' => [$tenant, ['source', 'publication_revision']],
            'intl_rate_batches' => [$tenant, ['generation', 'state']],
            'intl_rate_current' => [$tenant, ['source', 'generation']],
            'intl_reference_datasets' => [$tenant, ['state']],
            'intl_reference_records' => [$tenant, ['provenance', 'kind', 'namespace']],
            'intl_reference_aliases' => [$tenant, ['namespace']],
            'intl_reference_current' => [$tenant, ['generation']],
        ], module: $module, scope: $scope, after: $after);
    }
}
