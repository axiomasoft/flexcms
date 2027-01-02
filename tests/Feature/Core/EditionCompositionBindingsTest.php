<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Compositions;
use App\Composition\Edition;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Internal\DocumentRows;
use Flex\Dam\Attachments\Contracts\MediaAttachments;
use Flex\Dam\Attachments\Laravel\SqlMediaAttachments;
use Flex\Dam\Contracts\AssetConversionResolver;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Dam\SqlConversionResolver;
use Flex\Dam\Files\Contracts\MediaLibrary;
use Flex\Dam\Files\Laravel\SqlMediaLibrary;
use Flex\Dam\Internal\MediaOperationStore;
use Flex\Dam\Revocation\TombstoneReplayer;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Time\Laravel\LaravelClock;
use Flex\Media\Filament\MediaPicker;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Usage\CmsPlacementUsageProvider;
use Flex\Media\Usage\PlacementRepository;
use Flex\Notifications\Delivery\Contracts\DeliveryExecution;
use Flex\Notifications\Inbox\Contracts\NotificationCenter;
use Flex\Notifications\Preferences\Contracts\PreferenceRepository;
use Flex\Notifications\Runtime\Internal\DeliveryCoordinator;
use Flex\Notifications\Runtime\Internal\DeliveryIntents;
use Flex\Notifications\Runtime\Internal\DigestWakeupHandler;
use Flex\Notifications\Runtime\Internal\SettingsPreferenceRepository;
use Flex\Notifications\Runtime\Internal\SqlNotificationCenter;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Internal\ManifestMemo;
use Flex\Publication\Internal\ReleaseRows;
use Flex\Publication\Scheduling\ScheduledReleasePlanner;
use Flex\Render\BlockCompilePolicy;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Flex\Render\Release\BlockReleases;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\QueueRegistry;
use Flex\Scheduler\SchedulerServiceProvider;
use Flex\Seo\Repositories\SeoMetaRepository;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

/**
 * Gate 1 (T-01): boots every edition composition with zero container doubles and resolves
 * every `Flex\` binding. Only bindings requiring runtime request/auth/cell state are exempted,
 * each with an explicit reason and expected exception class.
 */
final class EditionCompositionBindingsTest extends TestCase
{
    /** @var array<class-string, class-string<Throwable>> */
    private const array RUNTIME_STATE_BINDINGS = [
        // Requires an authenticated user in the current request/job context.
        Principal::class => AuthenticationException::class,
        // Requires distributed cell secret mount configuration (runtime.service_id / runtime.secrets_dir).
        FileSecrets::class => RuntimeException::class,
        QueueRegistry::class => RuntimeException::class,
    ];

    private int $bootedApps = 0;

    protected function tearDown(): void
    {
        while ($this->bootedApps > 0) {
            restore_error_handler();
            restore_exception_handler();
            $this->bootedApps--;
        }
        RegisterProviders::flushState();

        parent::tearDown();
    }

    /** @return iterable<string, array{Edition, int}> */
    public static function editions(): iterable
    {
        yield 'platform-core' => [Edition::PlatformCore, 100];
        yield 'cms' => [Edition::Cms, 250];
        yield 'agency' => [Edition::Agency, 250];
    }

    #[DataProvider('editions')]
    public function test_every_flex_binding_resolves_for_edition(Edition $edition, int $minimumBindings): void
    {
        $tempDir = sys_get_temp_dir().'/flex-gate1-'.bin2hex(random_bytes(6));
        mkdir($tempDir, 0755, true);

        try {
            $app = $this->bootEdition($edition);
            $app->instance(BlockReleases::class, new BlockReleases(
                releasesDir: $tempDir.'/releases',
                bladeCacheDir: $tempDir.'/blade',
                publicAssetsDir: $tempDir.'/assets',
            ));

            $bindings = $this->flexBindings($app);
            self::assertGreaterThanOrEqual($minimumBindings, count($bindings));

            $blockReleaseFailures = 0;
            $unexpected = [];

            foreach ($bindings as $binding) {
                if (isset(self::RUNTIME_STATE_BINDINGS[$binding])) {
                    $this->assertExpectedFailure($app, $binding, self::RUNTIME_STATE_BINDINGS[$binding]);

                    continue;
                }

                try {
                    $app->make($binding);
                } catch (Throwable $error) {
                    if ($error instanceof BlockReleaseUnavailableException) {
                        $blockReleaseFailures++;
                    } else {
                        $unexpected[$binding] = $error::class.': '.$error->getMessage();
                    }
                }
            }

            self::assertSame([], $unexpected, "Unexpected binding failures in {$edition->value}: ".json_encode($unexpected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            if ($edition === Edition::PlatformCore) {
                self::assertSame(0, $blockReleaseFailures);
                self::assertFalse($app->bound(ScheduledReleasePlanner::class));

                return;
            }

            self::assertGreaterThan(0, $blockReleaseFailures, 'CMS/agency bindings must report BlockReleaseUnavailableException when no block release is active.');

            // Now bind a compiled BlockRegistry and assert zero remaining failures outside RUNTIME_STATE_BINDINGS.
            $app->instance(BlockRegistry::class, $this->emptyRegistry($tempDir));
            $afterRelease = [];
            foreach ($bindings as $binding) {
                if (isset(self::RUNTIME_STATE_BINDINGS[$binding])) {
                    continue;
                }
                try {
                    $app->make($binding);
                } catch (Throwable $error) {
                    $afterRelease[$binding] = $error::class.': '.$error->getMessage();
                }
            }

            self::assertSame([], $afterRelease, "Unexpected binding failures in {$edition->value} with active block release: ".json_encode($afterRelease, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            self::assertTrue($app->bound(ScheduledReleasePlanner::class));
        } finally {
            (new Filesystem)->deleteDirectory($tempDir);
        }
    }

    public function test_scheduled_release_planner_is_absent_without_scheduler_provider(): void
    {
        $providers = array_values(array_filter(
            Compositions::forEdition(Edition::Cms)->activeProviders(),
            static fn (string $provider): bool => $provider !== SchedulerServiceProvider::class,
        ));

        $app = $this->bootProviders($providers);
        self::assertFalse($app->bound(ScheduledReleasePlanner::class));
    }

    public function test_refactored_cms_service_dependencies_are_preserved(): void
    {
        $tempDir = sys_get_temp_dir().'/flex-ca17-'.bin2hex(random_bytes(6));
        mkdir($tempDir, 0755, true);

        try {
            $app = $this->bootEdition(Edition::Cms);
            $app->instance(BlockRegistry::class, $this->emptyRegistry($tempDir));

            $describe = static function (object $instance): array {
                $deps = [];
                foreach ((new \ReflectionClass($instance))->getProperties() as $prop) {
                    if ($prop->isStatic()) {
                        continue;
                    }
                    $val = $prop->getValue($instance);
                    $deps[$prop->getName()] = is_object($val) ? $val::class : get_debug_type($val);
                }

                return [$instance::class, $deps];
            };

            $services = [
                DocumentRepository::class,
                CompileType::class,
                BlueprintTypeGenerator::class,
                AssetPicker::class,
                PlacementRepository::class,
                CmsPlacementUsageProvider::class,
                PlacementVisibilityService::class,
                SeoMetaRepository::class,
                BlockCompilePolicy::class,
                ReleaseRepository::class,
            ];

            $snapshot = [];
            foreach ($services as $id) {
                $snapshot[$id] = $describe($app->make($id));
            }

            self::assertSame(DocumentRows::class, $snapshot[DocumentRepository::class][0]);
            self::assertSame(CompileType::class, $snapshot[CompileType::class][0]);
            self::assertSame(BlueprintTypeGenerator::class, $snapshot[BlueprintTypeGenerator::class][0]);
            self::assertSame(MediaPicker::class, $snapshot[AssetPicker::class][0]);
            self::assertSame(PlacementRepository::class, $snapshot[PlacementRepository::class][0]);
            self::assertSame(PostgresConnection::class, $snapshot[PlacementRepository::class][1]['connection']);
            self::assertSame(CmsPlacementUsageProvider::class, $snapshot[CmsPlacementUsageProvider::class][0]);
            self::assertSame(PostgresConnection::class, $snapshot[CmsPlacementUsageProvider::class][1]['connection']);
            self::assertSame(PlacementVisibilityService::class, $snapshot[PlacementVisibilityService::class][0]);
            self::assertSame(PostgresConnection::class, $snapshot[PlacementVisibilityService::class][1]['connection']);
            self::assertSame(SeoMetaRepository::class, $snapshot[SeoMetaRepository::class][0]);
            self::assertSame(PostgresConnection::class, $snapshot[SeoMetaRepository::class][1]['connection']);
            self::assertSame(BlockCompilePolicy::class, $snapshot[BlockCompilePolicy::class][0]);
            self::assertSame(ReleaseRows::class, $snapshot[ReleaseRepository::class][0]);
            self::assertSame(PostgresConnection::class, $snapshot[ReleaseRepository::class][1]['connection']);
            self::assertSame(ManifestMemo::class, $snapshot[ReleaseRepository::class][1]['manifestMemo']);

            self::assertSame(
                $app->make(DocumentRows::class),
                $app->make(DocumentRepository::class),
            );
            self::assertSame(
                $app->make(MediaPicker::class),
                $app->make(AssetPicker::class),
            );
            self::assertSame(
                $app->make(ReleaseRows::class),
                $app->make(ReleaseRepository::class),
            );
        } finally {
            (new Filesystem)->deleteDirectory($tempDir);
        }
    }

    public function test_refactored_core_service_dependencies_are_preserved(): void
    {
        $app = $this->bootEdition(Edition::Cms);

        $describe = static function (object $instance): array {
            $deps = [];
            foreach ((new \ReflectionClass($instance))->getProperties() as $prop) {
                if ($prop->isStatic()) {
                    continue;
                }
                $val = $prop->getValue($instance);
                $deps[$prop->getName()] = is_object($val) ? $val::class : get_debug_type($val);
            }

            return [$instance::class, $deps];
        };

        $services = [
            MediaOperationStore::class,
            MediaAttachments::class,
            MediaLibrary::class,
            AssetConversionResolver::class,
            TombstoneReplayer::class,
            DeliveryIntents::class,
            NotificationCenter::class,
            PreferenceRepository::class,
            DeliveryExecution::class,
            DigestWakeupHandler::class,
            ClockInterface::class,
        ];

        $snapshot = [];
        foreach ($services as $id) {
            $snapshot[$id] = $describe($app->make($id));
        }

        self::assertSame(MediaOperationStore::class, $snapshot[MediaOperationStore::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[MediaOperationStore::class][1]['connection']);
        self::assertSame(SqlMediaAttachments::class, $snapshot[MediaAttachments::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[MediaAttachments::class][1]['connection']);
        self::assertSame(SqlMediaLibrary::class, $snapshot[MediaLibrary::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[MediaLibrary::class][1]['connection']);
        self::assertSame(SqlConversionResolver::class, $snapshot[AssetConversionResolver::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[AssetConversionResolver::class][1]['connection']);
        self::assertSame(TombstoneReplayer::class, $snapshot[TombstoneReplayer::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[TombstoneReplayer::class][1]['connection']);
        self::assertSame(DeliveryIntents::class, $snapshot[DeliveryIntents::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[DeliveryIntents::class][1]['connection']);
        self::assertSame(SqlNotificationCenter::class, $snapshot[NotificationCenter::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[NotificationCenter::class][1]['connection']);
        self::assertSame(SettingsPreferenceRepository::class, $snapshot[PreferenceRepository::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[PreferenceRepository::class][1]['connection']);
        self::assertSame(DeliveryCoordinator::class, $snapshot[DeliveryExecution::class][0]);
        self::assertSame(DigestWakeupHandler::class, $snapshot[DigestWakeupHandler::class][0]);
        self::assertSame(PostgresConnection::class, $snapshot[DigestWakeupHandler::class][1]['connection']);
        self::assertSame(LaravelClock::class, $snapshot[ClockInterface::class][0]);

        self::assertSame(
            $app->make(DeliveryCoordinator::class),
            $app->make(DeliveryExecution::class),
        );
    }

    public function test_doctor_reports_disabled_optional_features_on_cms_edition(): void
    {
        $app = $this->bootEdition(Edition::Cms);
        $kernel = $app->make(Kernel::class);
        $exit = $kernel->call('flex:doctor', ['--json' => true]);
        $output = $kernel->output();
        self::assertSame(0, $exit, $output);

        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok'] ?? null);
        self::assertSame([], $payload['errors'] ?? null);

        $disabled = $payload['disabledFeatures'] ?? null;
        self::assertIsArray($disabled);

        foreach (['notifications', 'scheduler', 'workflow'] as $enabledByCms) {
            self::assertNotContains($enabledByCms, $disabled, "{$enabledByCms} must be enabled in cms edition (A-05).");
        }
        foreach (['chat', 'custom-fields', 'import-export', 'intl', 'search', 'tenancy', 'webhooks'] as $optionalOff) {
            self::assertContains($optionalOff, $disabled, "{$optionalOff} must be reported disabled in default cms edition.");
        }
    }

    private function bootEdition(Edition $edition): Application
    {
        return $this->bootProviders(Compositions::forEdition($edition)->activeProviders());
    }

    /** @param list<class-string<ServiceProvider>> $providers */
    private function bootProviders(array $providers): Application
    {
        $root = dirname(__DIR__, 3);
        RegisterProviders::flushState();
        $app = Application::configure(basePath: $root)
            ->withProviders($providers, withBootstrapProviders: false)
            ->withRouting()
            ->withExceptions(static function (): void {})
            ->create();

        // Providers may resolve immutable settings during registration. Supply the test
        // keyring as soon as the host configuration exists, before any provider sees it.
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
            $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
            $app['config']->set('cache.default', 'array');
            $app['config']->set('settings.active_kid', 'k1');
            $app['config']->set('settings.keys', ['k1' => 'base64:'.base64_encode(random_bytes(32))]);
        });

        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            $this->bootedApps++;
        }

        return $app;
    }

    /** @return list<string> */
    private function flexBindings(Application $app): array
    {
        $bindings = array_keys($app->getBindings());
        sort($bindings, SORT_STRING);

        return array_values(array_filter(
            $bindings,
            static fn (string $key): bool => str_starts_with($key, 'Flex\\'),
        ));
    }

    /** @param class-string<Throwable> $expected */
    private function assertExpectedFailure(Application $app, string $binding, string $expected): void
    {
        try {
            $app->make($binding);
            self::fail("Expected {$binding} to throw {$expected}.");
        } catch (Throwable $error) {
            self::assertInstanceOf($expected, $error, "Unexpected exception for {$binding}: {$error->getMessage()}");
        }
    }

    private function emptyRegistry(string $tempDir): BlockRegistry
    {
        return new BlockRegistry(
            releaseId: 'gate1',
            baseRelease: 'gate1',
            profile: 'cms',
            blocks: [],
            themes: [],
            projects: [],
            assets: new ReleaseAssets(
                releaseId: 'gate1',
                baseRelease: 'gate1',
                profile: 'cms',
                themeply: [],
                themeAssets: [],
                entries: [],
                manifestRelativePath: 'manifest.json',
                publicAssetsDir: $tempDir.'/assets',
                manifest: [],
            ),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: $tempDir.'/blade',
            checksum: str_repeat('0', 64),
        );
    }
}
