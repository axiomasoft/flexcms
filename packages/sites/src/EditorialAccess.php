<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\SiteDataContext;
use Illuminate\Support\Facades\DB;

/** Administration requires both installation actions. Delegating editorial work also requires publish. */
final class EditorialAccess
{
    public function administrator(): SiteUser
    {
        $actor = auth()->user();
        if (! $actor instanceof SiteUser || ! app(SiteDataContext::class)->has() || ! app()->bound(SiteScope::class)
            || app(SiteScope::class) != $actor->scope || app(Viewer::class)->kind() !== ViewerKind::Staff) {
            throw new Denied;
        }
        app(Authorize::class)->handle($actor->scope, app(Viewer::class), new ActionRequest('panel', 'enter', []))->enforce();
        app(SiteUserProvider::class)->member($actor->scope, $actor->principalId(), $actor->version);
        if (! $this->canAdminister($actor)) {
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
        if (! $upgrade && ! $this->canDelegate($actor)) {
            throw new Denied;
        }
        $data = app(SiteDataContext::class)->current();

        return DB::transaction(fn () => app(WorkScopeRunner::class)->run($data, function () use ($actor, $upgrade, $work) {
            app(SiteAccessGuard::class)->lockForWrite($actor->scope, $actor->principalId(), lockSiteExclusive: true);
            if ($this->administrator() != $actor || (! $upgrade && ! $this->canDelegate($actor))) {
                throw new Denied;
            }

            return $work($actor);
        }));
    }
}
