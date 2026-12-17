<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\{TenantContextResolver, WorkScopeRunner};
use FlexCMS\Sites\{Denied, ResolveSite, SiteScope, SitesModule, Viewer};
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final class Access
{
    public static function check(SiteScope $site, Viewer $viewer, string $right): string
    {
        if (!app()->bound('sites.data') || app(SiteScope::class) != $site || app(Viewer::class) != $viewer
            || Viewer::authenticated($site) != $viewer
            || !app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())
            || !app(AccessChecker::class)->allowed(auth()->user(), SitesModule::NODE, $right)) {
            throw new Denied();
        }
        app(ResolveSite::class)->assertCurrent($site);
        return auth()->user()->principalId();
    }

    public static function write(SiteScope $site, Viewer $viewer, string $right, Closure $work): mixed
    {
        $subject = self::check($site, $viewer, $right);
        return DB::transaction(fn () => app(WorkScopeRunner::class)->run(app('sites.data'),
            fn () => DB::transaction(function () use ($site, $viewer, $right, $subject, $work) {
                $installation = DB::table('dlv_installations')->where('installation_id', $site->installationId)
                    ->where('restore_epoch', $site->physical->restoreEpoch)->where('stage', 'ready')->sharedLock()->first();
                DB::table('sit_sites')->where($site->key()->columns())->sharedLock()->first();
                $member = DB::table('sit_users')->where($site->key()->columns())->where('subject_id', $subject)
                    ->where('version', $viewer->version)->whereNull('revoked_at')->sharedLock()->first();
                if (!$member || !$installation?->active_release) {
                    throw new Denied();
                }
                $user = ['principal_type' => 'user', 'principal_id' => $subject];
                $roles = DB::table('aut_role_assignments')->where($user)->orderBy('role_id')->sharedLock()->pluck('role_id');
                DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('action', $right)->sharedLock()->get();
                DB::table('aut_direct_grants')->where($user)->sharedLock()->get();
                self::check($site, $viewer, $right);
                return $work($installation->active_release);
            })));
    }
}
