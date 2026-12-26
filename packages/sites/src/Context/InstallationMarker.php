<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use FlexCMS\Sites\Installation\VerifiedInstall;
use Illuminate\Database\ConnectionInterface;

final readonly class InstallationMarker implements PhysicalBindingVerifier
{
    public function __construct(private IndependentControlStore $topology, private ProfileRuntimeContext $runtime) {}

    /** Read-only adapter for the T02 Delivery singleton on the actual writer. */
    public function on(ConnectionInterface $connection): \stdClass
    {
        $data = $this->topology->application($connection);
        $rows = $connection->table('dlv_installations')->useWritePdo()->limit(2)->get();
        $row = $rows->first();
        if ($rows->count() !== 1 || $row === null || $row->installation_id !== $data['installation']
            || $row->profile !== ($this->runtime->profile() === 'store' ? 'store' : 'cms')
            || $row->deployment_id !== $data['deployment'] || $row->stage !== (app()->bound(VerifiedInstall::class) ? 'installing' : 'ready')) {
            throw new ScopeContextMismatch('sites.installation');
        }

        return $row;
    }

    public function verify(PhysicalBinding $binding, TenantContext $context, ConnectionInterface $connection): void
    {
        $m = $this->on($connection);
        if (! $context->isBoxed() || $context->workspace instanceof WorkspaceRef || $context->id() !== $m->account_id
            || $binding->deploymentId !== $m->deployment_id || $binding->bindingId !== $m->binding_id
            || $binding->bindingGeneration !== $m->binding_generation || $binding->accountIncarnation !== $m->account_incarnation
            || $binding->restoreEpoch !== $m->restore_epoch) {
            throw new ScopeContextMismatch('sites.marker');
        }
    }
}
