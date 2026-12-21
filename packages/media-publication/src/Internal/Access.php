<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\{CurrentWorkScope, WorkScopeRunner};
use CoreX\Media\Data\MediaContext;
use FlexCMS\Sites\{ActionRequest, Authorize, Denied, SiteScope, SitesModule, Viewer};
use Illuminate\Support\Facades\DB;
use Vaulter\Database\VaulterDatabase;

final class Access
{
    public static function staff(SiteScope $site, Viewer $viewer, string $right): MediaContext
    {
        if (!app()->bound('sites.data') || !app()->bound(SiteScope::class) || app(SiteScope::class) != $site
            || app(Viewer::class) != $viewer || Viewer::authenticated($site) != $viewer) {
            throw new Denied('membership');
        }
        app(Authorize::class)->handle($site, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        if (!app(AccessChecker::class)->allowed(auth()->user(), SitesModule::NODE, $right)) {
            throw new Denied('media_right');
        }
        $scope = app('sites.data');
        $tenant = app(CurrentWorkScope::class)->assert($scope, DB::connection());
        return new MediaContext($tenant, $scope->principalKind, $scope->principalId);
    }

    public static function write(SiteScope $site, Viewer $viewer, string $right, Closure $work): mixed
    {
        $db = app(VaulterDatabase::class);
        if (!app()->bound('sites.data') || $db->connection() !== DB::connection()) {
            throw new Denied('media_scope');
        }
        return $db->transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'),
            function () use ($site, $viewer, $right, $work) {
                // Keep T03 membership and the role behind the final decision stable through commit.
                $subject = ['principal_type' => 'user', 'principal_id' => app('sites.data')->principalId];
                $key = $site->key()->columns();
                DB::table('sit_sites')->where($key)->sharedLock()->first();
                $member = DB::table('sit_users')->where($key)->where('subject_id', $subject['principal_id'])
                    ->where('version', $viewer->version)->whereNull('revoked_at')->sharedLock()->first();
                if (!$member) {
                    throw new Denied('membership');
                }
                $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
                DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', SitesModule::NODE)
                    ->sharedLock()->get(['action', 'scope']);
                DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);
                return $work(self::staff($site, $viewer, $right));
            }));
    }
}
