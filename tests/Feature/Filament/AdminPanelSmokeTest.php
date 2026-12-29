<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Filament\AzGuardPlugin;
use CoreX\Panels\Data\PanelContribution;
use CoreX\Panels\Registry\PanelContributionRegistry;
use Filament\FilamentManager;
use Filament\Panel;
use Filament\PanelRegistry;
use FlexCMS\Chat\Filament\ChatPanelContribution;
use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Extensions\Filament\ExtensionsPanelContribution;
use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Media\Filament\MediaPanelContribution;
use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\System\Filament\SystemPanelContribution;
use FlexStore\Storefront\Filament\StorefrontPanelContribution;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\ViewServiceProvider;
use Livewire\LivewireServiceProvider;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\PackmanFilamentPlugin;
use PHPUnit\Framework\TestCase;

final class AdminPanelSmokeTest extends TestCase
{
    public function test_cms_and_full_panels_register_all_expected_filament_admin_routes(): void
    {
        $coreContributions = [
            SitePanelContribution::contribution(),
            ContentPanelContribution::contribution(),
            PublicationPanelContribution::contribution(),
            MediaPanelContribution::contribution(),
            ExtensionsPanelContribution::contribution(),
            SystemPanelContribution::contribution(),
        ];

        $coreRoutes = $this->collectPanelRouteUris($coreContributions, []);

        foreach ([
            'admin/login',
            'admin/logout',
            'admin',
            'admin/pages',
            'admin/media',
            'admin/extensions',
            'admin/settings/overview',
            'admin/developer/doctor',
            'admin/developer/blueprints',
            'admin/developer/updates',
            'admin/developer/recovery',
            'admin/publication/releases',
            'admin/publication/redirects',
        ] as $expected) {
            self::assertContains($expected, $coreRoutes, "Missing CMS Filament route: {$expected}");
        }

        self::assertNotContains('admin/catalog', $coreRoutes);
        self::assertNotContains('admin/orders', $coreRoutes);
        self::assertNotContains('admin/chat-spaces', $coreRoutes);
        self::assertNotContains('admin/forms', $coreRoutes);
        self::assertNotContains('admin/submissions', $coreRoutes);

        $fullRoutes = $this->collectPanelRouteUris([
            ...$coreContributions,
            FormsPanelContribution::contribution(),
            StorefrontPanelContribution::contribution(),
            ChatPanelContribution::contribution(),
        ], ['forms', 'store', 'chat']);

        foreach ([
            'admin/forms',
            'admin/submissions',
            'admin/catalog',
            'admin/orders',
            'admin/chat-spaces',
        ] as $expected) {
            self::assertContains($expected, $fullRoutes, "Missing full Filament route: {$expected}");
        }
    }

    /**
     * @param  list<PanelContribution>  $contributions
     * @param  list<string>  $features
     * @return list<string>
     */
    private function collectPanelRouteUris(array $contributions, array $features): array
    {
        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        try {
            $app->singleton('config', static fn (): Repository => new Repository([
                'app' => [
                    'locale' => 'en',
                    'fallback_locale' => 'en',
                    'key' => 'base64:'.base64_encode(random_bytes(32)),
                ],
                'flexcms' => ['brand_name' => 'FlexCMS'],
                'packman-filament' => [],
                'azguard-filament' => [],
                'livewire' => [
                    'class_namespace' => 'App\\Livewire',
                    'view_path' => $root.'/resources/views/livewire',
                    'layout' => 'components.layouts.app',
                    'lazy_placeholder' => null,
                    'temporary_file_upload' => ['disk' => null, 'rules' => null, 'directory' => null, 'middleware' => null, 'preview_mimes' => [], 'max_upload_time' => 5, 'cleanup' => true],
                    'render_on_redirect' => false,
                    'legacy_model_binding' => false,
                    'inject_assets' => true,
                    'navigate' => ['show_progress_bar' => true, 'progress_bar_color' => '#2299dd'],
                    'inject_morph_markers' => true,
                    'pagination_theme' => 'tailwind',
                ],
                'view' => [
                    'paths' => [$root.'/resources/views'],
                    'compiled' => sys_get_temp_dir(),
                ],
            ]));

            $events = new Dispatcher($app);
            $app->instance('events', $events);
            $router = new Router($events, $app);
            $app->instance('router', $router);
            $app->instance(Registrar::class, $router);
            $app->singleton('files', static fn (): Filesystem => new Filesystem);

            $app->register(ViewServiceProvider::class);
            $app->register(LivewireServiceProvider::class);
            $app->singleton(PanelRegistry::class);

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

            $registry = new PanelContributionRegistry;
            $registry->setEnabledFeatures($features);
            foreach ($contributions as $contribution) {
                $registry->register($contribution);
            }
            $app->instance(PanelContributionRegistry::class, $registry);

            $panel = AdminPanelProvider::configurePanel(Panel::make()->id('admin')->path('admin'));

            $filament = new FilamentManager;
            $filament->registerPanel($panel);
            $app->instance('filament', $filament);

            require $root.'/vendor/filament/filament/routes/web.php';

            /** @var RouteCollection $collection */
            $collection = $router->getRoutes();
            $uris = [];
            foreach ($collection->getRoutes() as $route) {
                $uris[] = $route->uri();
            }

            if ($uris === []) {
                self::fail('Filament registered zero routes.');
            }

            return array_values(array_unique($uris));
        } finally {
            Facade::setFacadeApplication(null);
            Facade::clearResolvedInstances();
            Container::setInstance(null);
        }
    }
}
