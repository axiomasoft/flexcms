<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Foundation\Data\LifecycleBlocker;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\ReferenceCursor;
use Flex\Foundation\Foundation\Data\ReferencePage;
use Flex\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CoreModuleReferences implements ModuleReferences
{
    public function __construct(private DatabaseManager $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/foundation';
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->connection();
        $this->current->assert(scope: $scope, connection: $tenant);

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'sys_settings' => [$tenant, ['setting_key', 'namespace']],
            'sys_audit_log' => [$tenant, ['entity_type'], fn (array $row, string $id): LifecycleBlocker => new LifecycleBlocker(owner: $this->owner(), resourceKind: 'sys_audit_log', resourceId: $id, scope: $scope, requiredAction: 'retain-original-receipt')],
            'sys_feature_flags' => [$tenant, ['module', 'key']],
            'sys_feature_overrides' => [$tenant, []],
            'sys_departments' => [$tenant, []],
            'sys_department_user' => [$tenant, []],
            'sys_pubsub_messages' => [$tenant, ['channel']],
            'sys_pubsub_cursors' => [$tenant, ['channel']],
            'sys_outbox_events' => [$tenant, ['event_type', 'status'], fn (array $row, string $id): LifecycleBlocker => new LifecycleBlocker(
                owner: $this->owner(), resourceKind: 'sys_outbox_events', resourceId: $id, scope: $scope, requiredAction: in_array($row['status'], ['sent'], true) ? 'retain-original-receipt' : 'drain-original-message',
            )],
            'sys_outbox_receipts' => [$tenant, ['consumer', 'event_id'], fn (array $row, string $id): LifecycleBlocker => new LifecycleBlocker(owner: $this->owner(), resourceKind: 'sys_outbox_receipts', resourceId: $id, scope: $scope, requiredAction: 'retain-original-receipt')],
        ], module: $module, scope: $scope, after: $after);
    }
}
