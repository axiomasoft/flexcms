<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Illuminate\Database\DatabaseManager;

final readonly class ProvisionRoute
{
    public function __construct(
        private DatabaseManager $database,
        private DatabaseScopeControl $control,
    ) {}

    public function ensure(InstallPlan $plan): void
    {
        if (! $this->database->connection('control')->table('scp_routes')->exists()) {
            InstallFailure::check($this->database->connection()->table('stp_steps')->count() === 1, 'route_lost');
            $this->control->register($plan->account, $plan->binding);
            $plan->boundary('effect.route');
        }
        $this->verify($plan);
    }

    /** @return array<string, mixed> */
    public function verify(InstallPlan $plan): array
    {
        $routes = $this->database->connection('control')->table('scp_routes')->useWritePdo()->limit(2)->get();
        $row = $routes->first();
        InstallFailure::check(is_object($row) && $routes->count() === 1
            && $row->account_id === $plan->account
            && is_string($row->used_epochs ?? null) && json_decode($row->used_epochs, true) === [$plan->binding->restoreEpoch]
            && ($row->module_closures ?? null) === null, 'foreign_route');
        $actual = $this->control->resolve(new AccountRef($plan->account, 'boxed', 'active', [], []));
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
