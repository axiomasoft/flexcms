<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use Closure;
use Filament\Facades\Filament;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Http\Request;

final class RequireSite
{
    /**
     * @param  Closure(Request): mixed  $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $scope = app(ResolveSite::class)->handle(SiteInput::http($request));

        return $this->run($scope, static fn (): mixed => $next($request));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function run(SiteScope $scope, Closure $work): mixed
    {
        $viewer = Viewer::authenticated($scope);

        return app(SiteExecution::class)->run($scope, $viewer, static function () use ($work): mixed {
            $user = SiteUser::fromGuard();
            $panel = Filament::getPanel('admin');
            if (! $user instanceof SiteUser || $panel === null || ! $user->canAccessPanel($panel)) {
                throw new Denied;
            }

            return $work();
        });
    }
}
