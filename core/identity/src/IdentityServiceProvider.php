<?php

declare(strict_types=1);

namespace Flex\Identity;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Identity\Http\StaffPanelRequestGuard;
use Flex\Identity\Models\Customer;
use Flex\Identity\Models\StaffUser;
use Flex\Panels\Contracts\PanelRequestGuard;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Relation::morphMap([
            'staff_user' => StaffUser::class,
        ]);

        $this->app->singleton(PanelRequestGuard::class, StaffPanelRequestGuard::class);
        $this->app->bindIf(Principal::class, static function (Application $app): Principal {
            $user = $app->make('auth')->guard()->user();

            return $user instanceof Principal ? $user : throw new AuthenticationException;
        });

        $config = $this->app->make(ConfigRepository::class);
        $defaultConnection = $config->get('database.default');
        if (
            $config->get('azguard.storages.default.connection') === null
            && (! is_string($defaultConnection) || ! $config->has('database.connections.'.$defaultConnection))
            && $config->has('database.connections.pgsql')
        ) {
            $config->set('azguard.storages.default.connection', 'pgsql');
        }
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

        SchemaExtensions::registerProviders($this->app, IdentitySchemaSets::class);
    }
}
