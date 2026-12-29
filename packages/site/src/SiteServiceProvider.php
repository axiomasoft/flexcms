<?php

declare(strict_types=1);

namespace FlexCMS\Site;

use AzGuard\Scopes\Contracts\AssignmentScopeMembership;
use AzGuard\Scopes\ModelAssignmentScopeDefinition;
use FlexCMS\Site\Capabilities\SiteCapabilities;
use FlexCMS\Site\Http\ResolveSite;
use FlexCMS\Site\Http\TrustProxiesConfig;
use FlexCMS\Site\Models\Customer;
use FlexCMS\Site\Models\Site;
use FlexCMS\Site\Models\StaffUser;
use FlexCMS\Site\Scopes\SiteMembership;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class SiteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SiteCapabilities::class);
        $this->app->singleton(SiteMembership::class);
        $this->app->bind(AssignmentScopeMembership::class, SiteMembership::class);
        $this->app->singleton(
            ModelAssignmentScopeDefinition::class,
            static fn (): ModelAssignmentScopeDefinition => ModelAssignmentScopeDefinition::make(Site::class, type: 'site'),
        );
        $this->app->singleton(
            ResolveSite::class,
            static fn (Application $app): ResolveSite => new ResolveSite($app->make(DatabaseManager::class)),
        );
        $this->app->singleton(
            TrustProxiesConfig::class,
            static fn (Application $app): TrustProxiesConfig => new TrustProxiesConfig($app->make(ConfigRepository::class)),
        );

        $config = $this->app->make(ConfigRepository::class);
        if (! $config->has('auth.guards.'.StaffUser::AUTH_GUARD)) {
            $config->set('auth.guards.'.StaffUser::AUTH_GUARD, [
                'driver' => 'session',
                'provider' => 'staff_users',
            ]);
        }
        if (! $config->has('auth.providers.staff_users')) {
            $config->set('auth.providers.staff_users', [
                'driver' => 'eloquent',
                'model' => StaffUser::class,
            ]);
        }
        if (! $config->has('auth.guards.'.Customer::AUTH_GUARD)) {
            $config->set('auth.guards.'.Customer::AUTH_GUARD, [
                'driver' => 'session',
                'provider' => 'customers',
            ]);
        }
        if (! $config->has('auth.providers.customers')) {
            $config->set('auth.providers.customers', [
                'driver' => 'eloquent',
                'model' => Customer::class,
            ]);
        }

        SchemaExtensions::registerProviders($this->app, SiteSchemaSets::class);
    }
}
