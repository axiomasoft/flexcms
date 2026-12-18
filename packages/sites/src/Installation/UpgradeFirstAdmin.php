<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\{Denied, EditorialAccess, SitesModule};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Read the two original Delivery receipts. Never infer the installer from a role name. */
final class UpgradeFirstAdmin
{
    public function handle(): void
    {
        app(EditorialAccess::class)->write($this->upgrade(...), upgrade: true);
    }

    private function upgrade(SiteUser $owner): void
    {
        require_once base_path('packages/delivery/src/Trust/autoload.php');
        $steps = DB::table('dlv_steps')->where($owner->scope->key()->columns())
            ->whereIn('step', ['admin.v1', 'role.v1'])->where('stage', 'done')->where('attempt', 1)
            ->whereNull('error_code')->sharedLock()->get();
        $admin = $steps->firstWhere('step', 'admin.v1');
        $grant = $steps->firstWhere('step', 'role.v1');
        if ($steps->count() !== 2 || !$admin || !$grant || $admin->operation_id !== $grant->operation_id
            || ($this->refs($admin)['subject'] ?? null) !== $owner->principalId()) {
            throw new Denied('owner');
        }
        $refs = $this->refs($grant);
        $original = CreateFirstAdmin::rights();
        $expected = CreateFirstAdmin::editorialRights();
        $previous = array_values(array_diff($expected, ['inbox']));
        if (!in_array($refs['rights'] ?? null, [$original, $previous, $expected], true)
            || !Str::isUuid($refs['role'] ?? null)
            || !Str::isUuid($refs['assignment'] ?? null)) {
            throw new Denied('owner');
        }
        $role = $refs['role'];
        $row = DB::table('aut_roles')->where('id', $role)->whereNull('deleted_at')
            ->where('is_system', false)->lockForUpdate()->first();
        $assignments = DB::table('aut_role_assignments')->where('role_id', $role)->lockForUpdate()->get();
        $assignment = $assignments->first();
        if (!$row || $assignments->count() !== 1 || $assignment->id !== $refs['assignment']
            || $assignment->principal_type !== 'user' || $assignment->principal_id !== $owner->principalId()
            || $assignment->workspace_id !== null || $assignment->expires_at !== null) {
            throw new Denied('owner');
        }
        if (CreateFirstAdmin::matchesRights($role, $expected)) {
            return;
        }
        $actual = null;
        foreach ([$original, $previous] as $matrix) {
            if (($refs['rights'] === $matrix || ($refs['rights'] === $original && $matrix === $previous))
                && CreateFirstAdmin::matchesRights($role, $matrix)) {
                $actual = $matrix;
                break;
            }
        }
        if ($actual === null) {
            throw new Denied('role_unavailable');
        }
        foreach (array_diff($expected, $actual) as $action) {
            app(RoleAdministration::class)->setScope($role, SitesModule::NODE, $action, Scope::Account);
        }
        if (!CreateFirstAdmin::matchesRights($role, $expected)) {
            throw new Denied('role_unavailable');
        }
    }

    private function refs(object $step): array
    {
        $refs = json_decode($step->result_refs, true);
        if (!is_array($refs) || !hash_equals($step->postcondition_digest, CanonicalJson::digest($refs))) {
            throw new Denied('owner');
        }
        return $refs;
    }
}
