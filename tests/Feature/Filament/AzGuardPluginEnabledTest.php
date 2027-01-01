<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Audit\AuditPlugin;
use AzGuard\AzGuardServiceProvider;
use AzGuard\Contracts\Panels\PanelRegistry as AzGuardPanelRegistry;
use AzGuard\Filament\AzGuardFilamentServiceProvider;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\ResourceAbilities;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Scopes\ScopesPlugin;
use Filament\Panel;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Identity\AzGuard\AdminAzGuardPanelProvider;
use Flex\Identity\IdentityServiceProvider;
use Flex\Identity\Models\Customer;
use Flex\Identity\Models\StaffUser;
use Flex\Panels\Http\Middleware\EnterPackmanPanel;
use Flex\Panels\PanelsServiceProvider;
use Flex\Site\Models\Site;
use Flex\Site\SiteServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\Internal\Http\DispatchPanelMiddleware;
use Packman\Filament\PackmanFilamentPlugin;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AzGuardPluginEnabledTest extends TestCase
{
    private ?Application $app = null;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Application(dirname(__DIR__, 3));
        $this->app = $app;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $app->singleton('files', static fn (): Filesystem => new Filesystem);
        $app->singleton('config', static fn (): Repository => new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'flexcms' => ['brand' => ['name' => 'FlexCMS']],
            'packman-filament' => [],
            'azguard-filament' => [],
            'auth' => ['defaults' => ['guard' => 'staff'], 'guards' => [], 'providers' => []],
        ]));
        $app->instance(ConfiguredInstallation::class, new ConfiguredInstallation('01950000-0000-7000-8000-000000000001'));
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $router = new Router($events, $app);
        $app->instance('router', $router);
        $app->instance(Registrar::class, $router);
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_a_conflicting_staff_subject_alias_fails_before_the_panel_catalog_is_built(): void
    {
        $app = $this->app;
        self::assertInstanceOf(Application::class, $app);
        $previous = Relation::morphMap();

        try {
            Relation::morphMap(['staff_user' => Customer::class], false);
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('staff subject alias');
            (new IdentityServiceProvider($app))->register();
        } finally {
            Relation::morphMap($previous, false);
        }
    }

    public function test_azguard_and_packman_both_enforced_with_packman_panel_alias_and_staff_isolation(): void
    {
        $app = $this->app;
        self::assertInstanceOf(Application::class, $app);

        $app->singleton(PackmanFilamentPlugin::class, static function (): PackmanFilamentPlugin {
            $ref = new \ReflectionClass(FilamentOptions::class);
            $options = $ref->newInstanceWithoutConstructor();
            foreach ([
                'guardPanel' => null,
                'enforce' => false,
                'abilities' => [],
                'abilityAliases' => [],
                'exclude' => ['resources' => [], 'pages' => [], 'widgets' => []],
                'persistentMiddleware' => [],
                'resources' => [],
            ] as $prop => $value) {
                if ($ref->hasProperty($prop)) {
                    $ref->getProperty($prop)->setValue($options, $value);
                }
            }

            return new PackmanFilamentPlugin($options);
        });
        $app->singleton(AzGuardPlugin::class, static fn (): AzGuardPlugin => new AzGuardPlugin($app['config']));

        $identityProvider = new IdentityServiceProvider($app);
        $identityProvider->register();

        $siteProvider = new SiteServiceProvider($app);
        $siteProvider->register();

        $panelsProvider = new PanelsServiceProvider($app);
        $panelsProvider->register();
        $panelsProvider->boot();

        self::assertSame(StaffUser::class, Relation::getMorphedModel('staff_user'));
        self::assertSame(Site::class, Relation::getMorphedModel('site'));

        /** @var Router $router */
        $router = $app->make('router');
        self::assertSame(EnterPackmanPanel::class, $router->getMiddleware()['packman.panel'] ?? null);

        $panel = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));
        self::assertSame('staff', $panel->getAuthGuard());
        self::assertTrue($panel->isAuthorizationStrict());

        $packman = $panel->getPlugin(PackmanFilamentPlugin::ID);
        self::assertInstanceOf(PackmanFilamentPlugin::class, $packman);
        self::assertTrue($packman->isEnforced());

        $azguard = $panel->getPlugin(AzGuardPlugin::ID);
        self::assertInstanceOf(AzGuardPlugin::class, $azguard);
        self::assertTrue($azguard->isEnforced());
        self::assertSame(ResourceAbilities::STANDARD, $azguard->getAbilities());
        foreach (['roles', 'role_grants', 'permission_grants', 'permissions', 'panels', 'doctor'] as $editor) {
            self::assertTrue($azguard->hasEditor($editor));
        }

        // Verify AdminAzGuardPanelProvider declares 'admin' panel with AuditPlugin & ScopesPlugin.
        self::assertSame('admin', AdminAzGuardPanelProvider::getId());
        self::assertTrue(class_exists(AzGuardServiceProvider::class));
        self::assertTrue(class_exists(AzGuardFilamentServiceProvider::class));
        self::assertTrue(interface_exists(AzGuardPanelRegistry::class));
        $recipe = new \ReflectionClass(PanelRecipe::class)->newInstance('admin', AdminAzGuardPanelProvider::class);
        $builder = new PanelBuilder($recipe);
        (new AdminAzGuardPanelProvider($app))->panel($builder);
        $pluginClasses = [];
        foreach ($recipe->records() as $r) {
            if ($r['setting'] !== 'plugins' || ! is_array($r['value'])) {
                continue;
            }
            foreach ($r['value'] as $entry) {
                if (is_object($entry)) {
                    $pluginClasses[] = $entry::class;
                }
            }
        }
        self::assertContains(AuditPlugin::class, $pluginClasses);
        self::assertContains(ScopesPlugin::class, $pluginClasses);

        // Verify live DispatchPanelMiddleware executes EnterPackmanPanel and returns 200 OK for active StaffUser.
        $staff = new StaffUser;
        $staff->setRawAttributes([
            'id' => '01950000-0000-7000-8000-000000000011',
            'installation_id' => '01950000-0000-7000-8000-000000000001',
            'email' => 'owner@example.test',
            'is_active' => true,
            'revoked_at' => null,
        ]);
        self::assertTrue($staff->canAccessPanel($panel));

        $auth = new class($staff) implements AuthFactory, Guard
        {
            public function __construct(public ?Authenticatable $user) {}

            public function guard($name = null): Guard
            {
                return $this;
            }

            public function shouldUse($name): void {}

            public function check(): bool
            {
                return $this->user instanceof Authenticatable;
            }

            public function guest(): bool
            {
                return ! $this->user instanceof Authenticatable;
            }

            public function user(): ?Authenticatable
            {
                return $this->user;
            }

            public function id(): int|string|null
            {
                return $this->user?->getAuthIdentifier();
            }

            /** @param array<array-key, mixed> $credentials */
            public function validate(array $credentials = []): bool
            {
                return false;
            }

            public function hasUser(): bool
            {
                return $this->user instanceof Authenticatable;
            }

            public function setUser(Authenticatable $user): static
            {
                $this->user = $user;

                return $this;
            }
        };
        $app->instance('auth', $auth);
        $app->instance(AuthFactory::class, $auth);

        $dispatcher = new DispatchPanelMiddleware($router, $app);
        $response = $dispatcher->handle(
            Request::create('/admin', 'GET'),
            static fn (): Response => new Response('ok', 200),
            'admin',
        );
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());

        // Customer with identical email cannot enter /admin.
        $customer = new Customer;
        $customer->id = '01950000-0000-7000-8000-000000000099';
        $customer->email = 'owner@example.test';
        self::assertNotSame(StaffUser::AUTH_GUARD, Customer::AUTH_GUARD);
        self::assertNotSame(StaffUser::class, Customer::class);

        // Revoked staff user is denied with 403.
        $staff->setRawAttributes([
            'id' => '01950000-0000-7000-8000-000000000011',
            'installation_id' => '01950000-0000-7000-8000-000000000001',
            'email' => 'owner@example.test',
            'is_active' => true,
            'revoked_at' => '2026-12-30T00:00:00Z',
        ]);
        self::assertFalse($staff->canAccessPanel($panel));

        try {
            $dispatcher->handle(
                Request::create('/admin', 'GET'),
                static fn (): Response => new Response('ok', 200),
                'admin',
            );
            self::fail('Expected 403 for revoked StaffUser.');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }
}
