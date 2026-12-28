<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

use CoreX\Context\Data\AccountRef;
use CoreX\Context\Laravel\DatabaseScopeControl;
use Illuminate\Support\Facades\DB;

final class ProvisionRoute
{
    public function ensure(InstallPlan $plan): void
    {
        if (! DB::connection('control')->table('corex_scope_routes')->exists()) {
            InstallFailure::check(DB::table('dlv_steps')->count() === 1, 'route_lost');
            app(DatabaseScopeControl::class)->register($plan->account, $plan->binding);
            $plan->boundary('effect.route');
        }
        $this->verify($plan);
    }

    /** @return array<string, mixed> */
    public function verify(InstallPlan $plan): array
    {
        $control = DB::connection('control');
        $row = $control->table('corex_scope_routes')->first();
        InstallFailure::check(is_object($row) && $control->table('corex_scope_routes')->count() === 1
            && $row->account_id === $plan->account
            && is_string($row->used_epochs ?? null) && json_decode($row->used_epochs, true) === [$plan->binding->restoreEpoch]
            && ($row->module_closures ?? null) === null, 'foreign_route');
        $actual = app(DatabaseScopeControl::class)->resolve(new AccountRef($plan->account, 'boxed', 'active', [], []));
        $expected = $plan->binding;
        InstallFailure::check(
            $actual->deploymentId === $expected->deploymentId
            && $actual->bindingId === $expected->bindingId
            && $actual->bindingGeneration === $expected->bindingGeneration
            && $actual->accountIncarnation === $expected->accountIncarnation
            && $actual->restoreEpoch === $expected->restoreEpoch
            && $actual->mode === $expected->mode
            && $actual->controlRevision === $expected->controlRevision,
            'binding_conflict',
        );

        return [
            'deploymentId' => $actual->deploymentId,
            'bindingId' => $actual->bindingId,
            'bindingGeneration' => $actual->bindingGeneration,
            'accountIncarnation' => $actual->accountIncarnation,
            'restoreEpoch' => $actual->restoreEpoch,
            'mode' => $actual->mode,
            'controlRevision' => $actual->controlRevision,
        ];
    }
}
