<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\DatabaseManager;

final class SiteExecution
{
    public function run(SiteScope $scope, Viewer $viewer, Closure $work): mixed
    {
        if ($viewer != Viewer::authenticated($scope)) {
            throw new Denied('principal');
        }

        return $this->frame($scope, $viewer, function () use ($scope, $work) {
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
            $scope->physical->assertScope($data);
            $context = app(CurrentWorkScope::class)->assert($data);
            $dataContext = app(SiteDataContext::class);
            if ($dataContext->has()) {
                if (! $dataContext->matches($data)) {
                    throw new Denied('nested');
                }

                return $work($data);
            }
            if (app()->bound('sites.data')) {
                if (app('sites.data') != $data) {
                    throw new Denied('nested');
                }

                return $dataContext->run($data, $work);
            }

            // Authenticate the frame without admitting a write for a read or a panel guard.
            return app(WorkPrincipalAuthority::class)->run($data, $context, false, function () use ($dataContext, $data, $work) {
                app()->instance('sites.data', $data);
                try {
                    return $dataContext->run($data, $work);
                } finally {
                    app()->forgetInstance('sites.data');
                }
            });
        });
    }

    /** The outer boundary owns cleanup. Durable work resets scoped instances inside CoreX. */
    public function frame(SiteScope $scope, Viewer $viewer, Closure $work): mixed
    {
        app(ResolveSite::class)->assertCurrent($scope);
        if (app()->bound(SiteScope::class)) {
            if (app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
                throw new Denied('nested');
            }

            return $work();
        }
        $locale = app()->getLocale();
        $db = app(DatabaseManager::class);
        $name = $db->getDefaultConnection();
        app()->instance(SiteScope::class, $scope);
        app()->instance(Viewer::class, $viewer);
        try {
            app()->setLocale($scope->locale);

            return $work();
        } finally {
            app()->setLocale($locale);
            app()->forgetInstance(SiteScope::class);
            app()->forgetInstance(Viewer::class);
            $db->setDefaultConnection($name);
            // Livewire and Filament own the HTTP scope until response dehydration.
            if (! request()->attributes->get('sites.http')) {
                app()->forgetScopedInstances();
                if ($db->connection()->transactionLevel() === 0) {
                    $db->purge($name);
                }
            }
        }
    }
}
