<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Contracts\ModuleTableReferences;
use FlexCMS\Foundation\Foundation\Data\LifecycleBlocker;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Data\ReferenceCursor;
use FlexCMS\Foundation\Foundation\Data\ReferencePage;
use FlexCMS\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NotificationModuleReferences implements ModuleTableReferences
{
    public function __construct(private DatabaseManager $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/notifications';
    }

    public function moduleTables(): array
    {
        return ['ntf_notifications', 'ntf_deliveries', 'ntf_recipient_state', 'ntf_digest_runs', 'ntf_digest_items'];
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->connection();
        $this->current->assert(scope: $scope, connection: $tenant);

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'ntf_notifications' => [$tenant, ['source']],
            'ntf_deliveries' => [$tenant, ['channel', 'template_version', 'driver_version', 'provider_ticket', 'state'], fn (array $row, string $id): LifecycleBlocker => new LifecycleBlocker(
                owner: $this->owner(), resourceKind: 'ntf_deliveries', resourceId: $id, scope: $scope, requiredAction: in_array($row['state'], [DeliveryState::Completed->value, DeliveryState::PermanentlyFailed->value, DeliveryState::Exhausted->value, DeliveryState::Quarantined->value], true) ? 'retain-original-receipt' : 'reconcile-original-delivery',
            )],
            'ntf_recipient_state' => [$tenant, ['kind']],
            'ntf_digest_runs' => [$tenant, ['state']],
            'ntf_digest_items' => [$tenant, ['channel']],
        ], module: $module, scope: $scope, after: $after);
    }
}
