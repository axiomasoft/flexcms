<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\Panel;
use Filament\Resources\Resource;
use Flex\Content\Models\Document;
use Flex\Panels\Clusters\SettingsCluster;
use Flex\Panels\Concerns\ScopesToActiveScope;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Pages\SettingsOverviewPage;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Search\FlexGlobalSearchProvider;
use Flex\Site\Filament\SitePanelContribution;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

final class GlobalSearchHardeningTest extends AssembledAppTestCase
{
    public function createApplication(): Application
    {
        $root = dirname(__DIR__, 3);
        /** @var Application $app */
        $app = require $root.'/bootstrap/app.php';
        $app->afterResolving('filament', static function (object $filament) use ($root): void {
            if (! method_exists($filament, 'registerPanel')) {
                return;
            }
            $filament->registerPanel(
                Panel::make()
                    ->id('backoffice')
                    ->path('backoffice')
                    ->discoverClusters(
                        in: $root.'/core/panels/src/Clusters',
                        for: 'Flex\\Panels\\Clusters',
                    )
                    ->pages([
                        SettingsOverviewPage::class,
                    ]),
            );
        });
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', ['search_path' => self::SCHEMA] + TestEnvironment::pgConnectionConfig());

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        self::assertSame(
            0,
            Artisan::call('migrate', [
                '--path' => $root.'/packages/content/database/migrations/tenant',
                '--realpath' => true,
                '--force' => true,
            ]),
            Artisan::output(),
        );
        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        $admin = Filament::getPanel('admin');
        if ($admin instanceof Panel) {
            Filament::setCurrentPanel($admin);
        }
        parent::tearDown();
    }

    public function test_resource_global_search_escapes_like_wildcards_on_postgresql(): void
    {
        $now = now();
        $handles = [
            'promo-50%-off',
            'under_score_doc',
            'back\\slash-doc',
            'plain-regular-page',
        ];
        foreach ($handles as $handle) {
            DB::table('cms_documents')->insert([
                'installation_id' => $this->installationId,
                'site_id' => $this->siteId,
                'document_id' => (string) Str::uuid7(),
                'handle' => $handle,
                'kind' => 'page',
                'sort_order' => 0,
                'lock_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $adminPanel = Filament::getPanel('admin');
        self::assertInstanceOf(Panel::class, $adminPanel);
        $adminPanel->resources([SearchableDocumentResource::class]);
        Filament::setCurrentPanel($adminPanel);

        $provider = new FlexGlobalSearchProvider;

        self::assertSame(['promo-50%-off'], $this->titlesFromCategory($provider->getResults('%'), 'Documents'));
        self::assertSame(['under_score_doc'], $this->titlesFromCategory($provider->getResults('_'), 'Documents'));
        self::assertSame(['back\\slash-doc'], $this->titlesFromCategory($provider->getResults('\\'), 'Documents'));
        self::assertSame(['plain-regular-page'], $this->titlesFromCategory($provider->getResults('plain'), 'Documents'));
    }

    public function test_settings_search_derives_urls_from_nav_target_across_panel_paths(): void
    {
        $registry = $this->app->make(PanelContributionRegistry::class);
        $registry->register(SitePanelContribution::contribution());
        $registry->register(new PanelContribution(
            moduleId: 'flexcms/backoffice-settings-probe',
            settings: [
                new SettingsContribution(
                    key: 'backoffice.brand',
                    category: 'general',
                    label: 'Backoffice Brand',
                ),
                new SettingsContribution(
                    key: 'backoffice.custom',
                    category: 'general',
                    label: 'Custom Target Setting',
                    target: NavTarget::url('/custom/backoffice/settings'),
                ),
            ],
            panels: ['backoffice'],
        ));

        $provider = new FlexGlobalSearchProvider;

        // Default /admin panel resolves SettingsOverviewPage via NavTarget (not literal /admin/settings).
        $adminPanel = Filament::getPanel('admin');
        self::assertInstanceOf(Panel::class, $adminPanel);
        Filament::setCurrentPanel($adminPanel);

        $siteTitleResult = $this->firstResult($provider->getResults('Site Title'), 'Settings');
        self::assertInstanceOf(GlobalSearchResult::class, $siteTitleResult);
        self::assertStringEndsWith('/admin/settings/overview?search=site.title', $siteTitleResult->url);
        self::assertStringNotContainsString('/admin/settings?search=', $siteTitleResult->url);

        $adminOverview = $this->firstResult($provider->getResults('settings'), 'Settings');
        self::assertInstanceOf(GlobalSearchResult::class, $adminOverview);
        self::assertSame('Settings Overview', $adminOverview->title);
        self::assertStringEndsWith('/admin/settings/overview', $adminOverview->url);

        // Panel at /backoffice resolves settings URLs under /backoffice without leaking admin-only settings.
        $backofficePanel = Filament::getPanel('backoffice');
        self::assertInstanceOf(Panel::class, $backofficePanel);
        self::assertContains(SettingsCluster::class, $backofficePanel->getClusters());
        Filament::setCurrentPanel($backofficePanel);

        $brandResult = $this->firstResult($provider->getResults('Backoffice Brand'), 'Settings');
        self::assertInstanceOf(GlobalSearchResult::class, $brandResult);
        self::assertStringEndsWith('/backoffice/settings/overview?search=backoffice.brand', $brandResult->url);

        $customResult = $this->firstResult($provider->getResults('Custom Target Setting'), 'Settings');
        self::assertInstanceOf(GlobalSearchResult::class, $customResult);
        self::assertSame('/custom/backoffice/settings', $customResult->url);

        $backofficeOverview = $this->firstResult($provider->getResults('settings'), 'Settings');
        self::assertInstanceOf(GlobalSearchResult::class, $backofficeOverview);
        self::assertSame('Settings Overview', $backofficeOverview->title);
        self::assertStringEndsWith('/backoffice/settings/overview', $backofficeOverview->url);

        self::assertNull($this->firstResult($provider->getResults('Site Title'), 'Settings'));
    }

    /** @return list<string> */
    private function titlesFromCategory(?GlobalSearchResults $results, string $category): array
    {
        self::assertInstanceOf(GlobalSearchResults::class, $results);
        $items = $results->getCategories()->get($category);
        if ($items === null) {
            return [];
        }

        $titles = [];
        foreach ($items as $item) {
            self::assertInstanceOf(GlobalSearchResult::class, $item);
            self::assertIsString($item->title);
            $titles[] = $item->title;
        }

        return $titles;
    }

    private function firstResult(?GlobalSearchResults $results, string $category): ?GlobalSearchResult
    {
        if (! $results instanceof GlobalSearchResults) {
            return null;
        }
        $items = $results->getCategories()->get($category);
        if ($items === null) {
            return null;
        }

        foreach ($items as $item) {
            return $item instanceof GlobalSearchResult ? $item : null;
        }

        return null;
    }
}

final class SearchableDocumentResource extends Resource
{
    use ScopesToActiveScope;

    protected static ?string $model = Document::class;

    public static function getPluralModelLabel(): string
    {
        return 'Documents';
    }

    public static function canViewAny(): bool
    {
        return true;
    }

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['handle'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return (string) $record->getAttribute('handle');
    }

    public static function getGlobalSearchResultUrl(Model $record): string
    {
        return '/docs/'.rawurlencode((string) $record->getAttribute('handle'));
    }
}
