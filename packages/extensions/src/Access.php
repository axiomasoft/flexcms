<?php

declare(strict_types=1);

namespace FlexCMS\Extensions;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

final class Access
{
    public static function check(SiteScope $site, Viewer $viewer, string $right): string
    {
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser
            || ! app(SiteDataContext::class)->has()
            || ! app(SiteScope::class)->equals($site)
            || ! app(Viewer::class)->equals($viewer)
            || ! Viewer::authenticated($site)->equals($viewer)
            || ! app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())
            || ! app(AccessChecker::class)->allowed($user, SitesModule::NODE, $right)) {
            throw new Denied;
        }
        app(ResolveSite::class)->assertCurrent($site);

        return $user->principalId();
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $work
     * @return T
     */
    public static function write(SiteScope $site, Viewer $viewer, string $right, Closure $work): mixed
    {
        $subject = self::check($site, $viewer, $right);
        $data = app(SiteDataContext::class)->current();

        return DB::transaction(fn () => app(WorkScopeRunner::class)->run($data,
            fn () => DB::transaction(function () use ($site, $viewer, $right, $subject, $work) {
                $installation = app(InstallationMarkerReader::class)->findInstallation(
                    db: DB::connection(),
                    installationId: $site->installationId,
                    lock: true,
                    restoreEpoch: $site->physical->restoreEpoch,
                    stage: 'ready',
                );
                $member = app(SiteAccessGuard::class)->lockForAction($site, $subject, $viewer->version ?? -1, $right);
                $activeRelease = $installation !== null && property_exists($installation, 'active_release')
                    ? $installation->active_release
                    : null;
                if ($member === null || ! is_string($activeRelease) || $activeRelease === '') {
                    throw new Denied;
                }
                self::check($site, $viewer, $right);

                return $work($activeRelease);
            })));
    }
}
