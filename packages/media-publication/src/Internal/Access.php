<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Internal;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Media\Data\MediaContext;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Vaulter\Database\VaulterDatabase;

final class Access
{
    public static function staff(SiteScope $site, Viewer $viewer, string $right): MediaContext
    {
        $dataContext = app(SiteDataContext::class);
        if (! $dataContext->has()
            || ! app()->bound(SiteScope::class)
            || ! app(SiteScope::class)->equals($site)
            || ! app(Viewer::class)->equals($viewer)
            || ! Viewer::authenticated($site)->equals($viewer)) {
            throw new Denied('membership');
        }
        app(Authorize::class)->handle($site, $viewer, new ActionRequest('panel', 'enter', []))->enforce();
        $user = Auth::user();
        if (! $user instanceof Principal || ! app(AccessChecker::class)->allowed($user, SitesModule::NODE, $right)) {
            throw new Denied('media_right');
        }
        $scope = $dataContext->current();
        $tenant = app(CurrentWorkScope::class)->assert($scope, DB::connection());

        return new MediaContext($tenant, $scope->principalKind, $scope->principalId);
    }

    /**
     * @template T
     *
     * @param  Closure(MediaContext): T  $work
     * @return T
     */
    public static function write(SiteScope $site, Viewer $viewer, string $right, Closure $work): mixed
    {
        $db = app(VaulterDatabase::class);
        $dataContext = app(SiteDataContext::class);
        if (! $dataContext->has() || $db->connection() !== DB::connection()) {
            throw new Denied('media_scope');
        }
        $data = $dataContext->current();

        return $db->transaction(fn () => app(WorkScopeRunner::class)->run($data,
            function () use ($site, $viewer, $right, $data, $work): mixed {
                // Keep T03 membership and the role behind the final decision stable through commit.
                $member = app(SiteAccessGuard::class)->lockForWrite(
                    scope: $site,
                    subjectId: $data->principalId,
                    expectedMemberVersion: $viewer->version,
                    requireActiveMember: true,
                );
                if ($member === null) {
                    throw new Denied('membership');
                }

                return $work(self::staff($site, $viewer, $right));
            }));
    }
}
