<?php

declare(strict_types=1);

namespace Flex\Operations\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\ReferenceCursor;
use Flex\Foundation\Foundation\Data\ReferencePage;
use Flex\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Flex\Operations\Laravel\ApiSchemaConnections;
use Packman\Attributes\Internal;

#[Internal]
final readonly class OperationsModuleReferences implements ModuleReferences
{
    public function __construct(private ApiSchemaConnections $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/operations';
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->tenant();
        $this->current->assert(scope: $scope, connection: $tenant);
        $budget = $this->connections->budget();

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'sys_api_budget_buckets' => [$budget, ['key']],
            'sys_api_budget_reservations' => [$budget, ['recipe_hash', 'state']],
            'sys_api_idempotency' => [$tenant, ['operation_id', 'state']],
            'sys_api_bulk_operations' => [$tenant, ['operation_id', 'result_ref']],
        ], module: $module, scope: $scope, after: $after);
    }
}
