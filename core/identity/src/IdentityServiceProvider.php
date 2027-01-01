<?php

declare(strict_types=1);

namespace Flex\Identity;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Foundation\Context\Contracts\WorkPrincipalAuthority;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\AzGuard\AuthorityConnection;
use Flex\Identity\Http\AgentBearerGuard;
use Flex\Identity\Http\StaffPanelRequestGuard;
use Flex\Identity\Models\Customer;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Panels\AdminPackmanPanelProvider;
use Flex\Identity\Panels\StaffPanelAdmissionGate;
use Flex\Identity\Tokens\AgentTokenStore;
use Flex\Panels\Contracts\PanelRequestGuard;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Laravel\PanelExtensionBridge;
use Packman\Schema\Laravel\SchemaExtensions;

final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Relation::morphMap([
            'staff_user' => StaffUser::class,
        ]);

        $this->app->singleton(AdminOwnerGrant::class);
        $this->app->singleton(AgentTokenStore::class);
        $this->app->singleton(StaffPrincipalLookup::class, StaffUserPrincipalLookup::class);
        $this->app->scoped(WorkPrincipalAuthority::class, StaffWorkPrincipal::class);
        $this->app->singleton(PanelRequestGuard::class, StaffPanelRequestGuard::class);
        $this->app->singleton(StaffPanelAdmissionGate::class);
        $this->app->tag([StaffPanelAdmissionGate::class], PanelAdmissionGate::class);
        if ($this->app->bound(PanelRegistry::class)) {
            PanelExtensionBridge::registerProviders($this->app, [AdminPackmanPanelProvider::class]);
        } else {
            $this->app->afterResolving(PanelRegistry::class, function (): void {
                PanelExtensionBridge::registerProviders($this->app, [AdminPackmanPanelProvider::class]);
            });
        }
        $this->app->bindIf(Principal::class, static function (Application $app): Principal {
            $user = $app->make('auth')->guard()->user();

            return $user instanceof Principal ? $user : throw new AuthenticationException;
        });

        $config = $this->app->make(ConfigRepository::class);
        AuthorityConnection::register($this->app, $config);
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
        if (! $config->has('auth.guards.'.AgentBearerGuard::GUARD_NAME)) {
            $config->set('auth.guards.'.AgentBearerGuard::GUARD_NAME, [
                'driver' => AgentBearerGuard::DRIVER_NAME,
            ]);
        }

        $this->app->afterResolving('auth', function (AuthManager $auth, Application $app): void {
            $auth->extend(AgentBearerGuard::DRIVER_NAME, fn (Application $app): AgentBearerGuard => new AgentBearerGuard(
                app: $app,
                tokens: $app->make(AgentTokenStore::class),
                requestResolver: static fn (): Request => $app->make('request'),
            ));
        });

        SchemaExtensions::registerProviders($this->app, IdentitySchemaSets::class);
    }
}
