<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\EditorialAccess;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Support\CanonicalJson;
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
        $steps = DB::table('dlv_steps')->where($owner->scope->key()->columns())
            ->whereIn('step', ['admin.v1', 'role.v1'])->where('stage', 'done')->where('attempt', 1)
            ->whereNull('error_code')->sharedLock()->get();
        $admin = $steps->firstWhere('step', 'admin.v1');
        $grant = $steps->firstWhere('step', 'role.v1');
        if ($steps->count() !== 2 || $admin === null || $grant === null || $admin->operation_id !== $grant->operation_id
            || ($this->refs($admin)['subject'] ?? null) !== $owner->principalId()) {
            throw new Denied('owner');
        }
        $refs = $this->refs($grant);
        $original = CreateFirstAdmin::rights();
        $expected = CreateFirstAdmin::editorialRights();
        $previous = array_values(array_diff($expected, ['inbox']));
        if (! in_array($refs['rights'] ?? null, [$original, $previous, $expected], true)
            || ! is_string($refs['role'] ?? null) || ! Str::isUuid($refs['role'])
            || ! is_string($refs['assignment'] ?? null) || ! Str::isUuid($refs['assignment'])) {
            throw new Denied('owner');
        }
        $role = $refs['role'];
        $row = DB::table('aut_roles')->where('id', $role)->whereNull('deleted_at')
            ->where('is_system', false)->lockForUpdate()->first();
        $assignments = DB::table('aut_role_assignments')->where('role_id', $role)->lockForUpdate()->get();
        $assignment = $assignments->first();
        if ($row === null || $assignments->count() !== 1 || $assignment === null || $assignment->id !== $refs['assignment']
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
        $updated = DB::table('aut_role_matrix')->where('role_id', $role);
        $valid = $updated->count() === count($expected)
            && $updated->where('scope', 'account')->where('entity_key', SitesModule::NODE)
                ->whereNull('context_type')->whereNull('context_id')->whereIn('action', $expected)
                ->distinct()->count('action') === count($expected);
        if (! $valid) {
            throw new Denied('role_unavailable');
        }
    }

    /** @return array<string, mixed> */
    private function refs(\stdClass $step): array
    {
        $rawRefs = $step->result_refs;
        $digest = $step->postcondition_digest;
        if (! is_string($rawRefs) || ! is_string($digest)) {
            throw new Denied('owner');
        }
        $refs = json_decode($rawRefs, true);
        if (! is_array($refs) || ! hash_equals($digest, CanonicalJson::digest($refs))) {
            throw new Denied('owner');
        }

        return $refs;
    }
}
