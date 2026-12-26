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
    public function handle(Request $request, Closure $next): mixed
    {
        $scope = app(ResolveSite::class)->handle(SiteInput::http($request));

        return $this->run($scope, fn () => $next($request));
    }

    public function run(SiteScope $scope, Closure $work): mixed
    {
        $viewer = Viewer::authenticated($scope);

        return app(SiteExecution::class)->run($scope, $viewer, function () use ($work) {
            $user = auth()->user();
            if (! $user instanceof SiteUser || ! $user->canAccessPanel(Filament::getPanel('admin'))) {
                throw new Denied;
            }

            return $work();
        });
    }
}
