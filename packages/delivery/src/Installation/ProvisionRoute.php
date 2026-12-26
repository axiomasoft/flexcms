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

    public function verify(InstallPlan $plan): array
    {
        $control = DB::connection('control');
        $row = $control->table('corex_scope_routes')->first();
        InstallFailure::check($row && $control->table('corex_scope_routes')->count() === 1
            && $row->account_id === $plan->account && json_decode($row->used_epochs, true) === [$plan->binding->restoreEpoch]
            && $row->module_closures === null, 'foreign_route');
        $actual = app(DatabaseScopeControl::class)->resolve(new AccountRef($plan->account, 'boxed', 'active', [], []));
        InstallFailure::check($actual == $plan->binding, 'binding_conflict');

        return get_object_vars($actual);
    }
}
