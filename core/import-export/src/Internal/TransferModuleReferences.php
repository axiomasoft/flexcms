<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Data\ReferenceCursor;
use FlexCMS\Foundation\Foundation\Data\ReferencePage;
use FlexCMS\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class TransferModuleReferences implements ModuleReferences
{
    public function __construct(private DatabaseManager $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/import-export';
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->connection();
        $this->current->assert(scope: $scope, connection: $tenant);

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'xfer_jobs' => [$tenant, ['source_hash', 'mapping_hash', 'state']],
            'xfer_rows' => [$tenant, ['job_id']],
            'xfer_refs' => [$tenant, ['entity', 'job_id', 'state']],
            'xfer_outbox' => [$tenant, ['job_id', 'state']],
            'xfer_export_manifests' => [$tenant, ['job_id', 'state']],
            'xfer_export_parts' => [$tenant, ['state']],
            'xfer_steps' => [$tenant, ['job_id']],
        ], module: $module, scope: $scope, after: $after);
    }
}
