<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Foundation\Foundation\Data\LifecycleBlocker;
use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Data\ReferenceCursor;
use FlexCMS\Foundation\Foundation\Data\ReferencePage;
use FlexCMS\Foundation\Foundation\Laravel\SqlReferenceInventory;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final readonly class WebhookModuleReferences implements ModuleReferences
{
    public function __construct(private DatabaseManager $connections, private CurrentWorkScope $current) {}

    public function owner(): string
    {
        return 'flexcms/webhooks';
    }

    public function scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage
    {
        $tenant = $this->connections->connection();
        $this->current->assert(scope: $scope, connection: $tenant);

        return SqlReferenceInventory::scan(owner: $this->owner(), tables: [
            'sys_api_webhook_subscriptions' => [$tenant, ['topic', 'topic_version']],
            'sys_api_webhook_deliveries' => [$tenant, ['topic', 'topic_version', 'provider_ticket', 'effect_key', 'status'], fn (array $row, string $id): LifecycleBlocker => new LifecycleBlocker(
                owner: $this->owner(), resourceKind: 'sys_api_webhook_deliveries', resourceId: $id, scope: $scope, requiredAction: in_array($row['status'], ['succeeded', 'dead', 'quarantined'], true) ? 'retain-original-receipt' : 'reconcile-original-webhook',
            )],
            'sys_api_webhook_attempts' => [$tenant, []],
        ], module: $module, scope: $scope, after: $after);
    }
}
