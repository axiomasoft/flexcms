<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Sites\Auth\{SiteUser, SiteUserProvider};
use Illuminate\Support\Facades\DB;

/** Administration requires both installation actions. Delegating editorial work also requires publish. */
final class EditorialAccess
{
    public function administrator(): SiteUser
    {
        $actor = auth()->user();
        if (!$actor instanceof SiteUser || !app()->bound('sites.data') || !app()->bound(SiteScope::class)
            || app(SiteScope::class) != $actor->scope || app(Viewer::class)->kind() !== ViewerKind::Staff) {
            throw new Denied;
        }
        app(Authorize::class)->handle($actor->scope, app(Viewer::class), new ActionRequest('panel', 'enter', []))->enforce();
        app(SiteUserProvider::class)->member($actor->scope, $actor->principalId(), $actor->version);
        if (!$this->canAdminister($actor)) {
            throw new Denied;
        }
        return $actor;
    }

    public function canAdminister(SiteUser $actor): bool
    {
        $checker = app(AccessChecker::class);
        return $checker->allowed($actor, SitesModule::NODE, 'install')
            && $checker->allowed($actor, SitesModule::NODE, 'disable');
    }

    public function canDelegate(SiteUser $actor): bool
    {
        return app(AccessChecker::class)->allowed($actor, SitesModule::NODE, 'publish');
    }

    public function write(Closure $work, bool $upgrade = false): mixed
    {
        $actor = $this->administrator();
        if (!$upgrade && !$this->canDelegate($actor)) {
            throw new Denied;
        }
        return DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'), function () use ($actor, $upgrade, $work) {
            $key = $actor->scope->key()->columns();
            DB::table('sit_sites')->where($key)->lockForUpdate()->first();
            DB::table('sit_users')->where($key)->where('subject_id', $actor->principalId())->sharedLock()->first();
            $subject = ['principal_type' => 'user', 'principal_id' => $actor->principalId()];
            $ids = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
            DB::table('aut_role_matrix')->whereIn('role_id', $ids)->where('entity_key', SitesModule::NODE)
                ->sharedLock()->get(['action']);
            DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);
            if ($this->administrator() != $actor || (!$upgrade && !$this->canDelegate($actor))) {
                throw new Denied;
            }
            return $work($actor);
        }));
    }
}
