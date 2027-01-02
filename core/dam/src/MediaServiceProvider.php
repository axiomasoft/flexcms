<?php

declare(strict_types=1);

namespace Flex\Dam;

use Flex\Dam\Console\ReplayTombstonesCommand;
use Flex\Dam\Contracts\AssetConversionResolver;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\AssetUsageProvider;
use Flex\Dam\Contracts\DeletionBlocker;
use Flex\Dam\Contracts\ImageProcessor;
use Flex\Dam\Dam\AssetUrlBuilder;
use Flex\Dam\Dam\SqlAssetManager;
use Flex\Dam\Dam\SqlConversionResolver;
use Flex\Dam\Enums\ImageDriver;
use Flex\Dam\Gc\CompositeDeletionBlocker;
use Flex\Dam\Gc\FiveStageGarbageCollector;
use Flex\Dam\Internal\Commands\SweepMediaOperations;
use Flex\Dam\Internal\Jobs\ConvertMedia;
use Flex\Dam\Internal\Jobs\PurgeMedia;
use Flex\Dam\Internal\Support\MediaConfigSection;
use Flex\Dam\Internal\Support\MediaOptions;
use Flex\Dam\Internal\Support\ProcessingOptions;
use Flex\Dam\Internal\Support\ScannerOptions;
use Flex\Dam\Laravel\MediaBindingsRegistrar;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Processing\ImgproxyDriver;
use Flex\Dam\Processing\VipsDriver;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Dam\Revocation\TombstoneReplayer;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Dam\Security\UploadSecurityInspector;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Context\Laravel\WorkQueueHandlers;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Psr\Clock\ClockInterface;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MediaServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PackageRegistrar>> */
    private const array REGISTRARS = [MediaBindingsRegistrar::class];

    #[Override]
    public function register(): void
    {
        $this->callAfterResolving(WorkQueueHandlers::class, static fn (WorkQueueHandlers $handlers) => $handlers->tenant(ConvertMedia::class));
        $this->callAfterResolving(WorkQueueHandlers::class, static fn (WorkQueueHandlers $handlers) => $handlers->tenant(PurgeMedia::class));

        $this->app->register(VaulterServiceProvider::class);
        $this->app->register(VaulterMediaServiceProvider::class);
        $this->app->tag((new MediaModule)->schemaSetProviders(), SchemaSetProvider::class);

        $this->app->tag([MediaConfigSection::class], ConfigReportSection::class);

        $this->mergeConfigFrom(__DIR__.'/../config/flex-media.php', 'flex-media');

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }

        $this->configureVaulterContentScanner();
        $this->registerDamServices();

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(
                ArtisanStarting::class,
                static fn (ArtisanStarting $event) => $event->artisan->resolveCommands([
                    SweepMediaOperations::class,
                    ReplayTombstonesCommand::class,
                ]),
            );
        }
    }

    public function boot(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->boot($this->app);
        }

        if ($this->app->runningInConsole()) {
            $app = $this->app;
            $this->app->afterResolving(Schedule::class, static function (Schedule $schedule) use ($app): void {
                $cron = $app->make(MediaOptions::class)->sweepCron;
                if ($cron !== null) {
                    $schedule->command('flex:media:sweep')->cron($cron)->withoutOverlapping();
                }
            });
        }
    }

    private function configureVaulterContentScanner(): void
    {
        $config = $this->app->make(Repository::class);
        $scanner = $this->app->make(ScannerOptions::class);
        // Vaulter owns the capability. An override supplied by the host wins.
        if ($config->get('vaulter-media.scan.scanner') === null) {
            $config->set('vaulter-media.scan.scanner', $scanner->driver);
        }
        $this->app->singleton(ClamAvContentScanner::class, static fn (): ClamAvContentScanner => new ClamAvContentScanner(
            endpoint: $scanner->endpoint, timeoutSeconds: $scanner->timeoutSeconds,
        ));
    }

    private function registerDamServices(): void
    {
        $this->app->singleton(AssetUrlBuilder::class);
        $this->app->singleton(SvgSanitizer::class);
        $this->app->singleton(UploadSecurityInspector::class, static fn (Application $app): UploadSecurityInspector => new UploadSecurityInspector($app->make(MediaOptions::class)->limits));
        $this->app->singleton(GdDriver::class);
        $this->app->singleton(ImageProcessor::class, static function (Application $app): ImageProcessor {
            $options = $app->make(ProcessingOptions::class);
            $inspector = $app->make(UploadSecurityInspector::class);

            return match ($options->driver) {
                ImageDriver::Gd => $app->make(GdDriver::class),
                ImageDriver::Vips => new VipsDriver($options->vipsBinary, $inspector),
                ImageDriver::Imgproxy => new ImgproxyDriver($options->baseUrl, $options->keyHex, $options->saltHex, $inspector),
            };
        });

        $this->app->scoped(AssetConversionResolver::class, static fn (Application $app): SqlConversionResolver => new SqlConversionResolver(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));

        $this->app->scoped(AssetManager::class, static function (Application $app): SqlAssetManager {
            $scanOnUpload = $app->make(ScannerOptions::class)->enabledOnUpload;

            return new SqlAssetManager(
                connection: $app->make(DatabaseManager::class)->connection(),
                vaulterDatabase: $app->make(VaulterDatabase::class),
                blobStore: $app->make(BlobStore::class),
                blobPins: $app->make(BlobPins::class),
                inspector: $app->make(UploadSecurityInspector::class),
                svgSanitizer: $app->make(SvgSanitizer::class),
                imageProcessor: $app->make(ImageProcessor::class),
                clock: $app->make(ClockInterface::class),
                contentScanner: $scanOnUpload ? $app->make(ContentScanner::class) : null,
                scanOnUpload: $scanOnUpload,
                maxUploadBytes: $app->make(MediaOptions::class)->maxUploadBytes,
            );
        });

        $this->app->scoped(RevokeAsset::class, static fn (Application $app): RevokeAsset => new RevokeAsset(
            connection: $app->make(DatabaseManager::class)->connection(),
            clock: $app->make(ClockInterface::class),
            events: $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
        ));

        $this->app->scoped(TombstoneReplayer::class, static fn (Application $app): TombstoneReplayer => new TombstoneReplayer(
            connection: $app->make(DatabaseManager::class)->connection(),
            clock: $app->make(ClockInterface::class),
        ));

        $this->app->scoped(CompositeDeletionBlocker::class, static function (Application $app): CompositeDeletionBlocker {
            /** @var iterable<AssetUsageProvider> $providers */
            $providers = $app->tagged(AssetUsageProvider::class);
            /** @var iterable<DeletionBlocker> $blockers */
            $blockers = $app->tagged(DeletionBlocker::class);

            return new CompositeDeletionBlocker($providers, $blockers);
        });
        $this->app->bind(DeletionBlocker::class, CompositeDeletionBlocker::class);

        $this->app->scoped(FiveStageGarbageCollector::class, static fn (Application $app): FiveStageGarbageCollector => new FiveStageGarbageCollector(
            connection: $app->make(DatabaseManager::class)->connection(),
            vaulterDatabase: $app->make(VaulterDatabase::class),
            blobPins: $app->make(BlobPins::class),
            blobGc: $app->make(BlobGarbageCollector::class),
            deletionBlocker: $app->make(CompositeDeletionBlocker::class),
            clock: $app->make(ClockInterface::class),
            reconciler: $app->bound(BlobReconciler::class) ? $app->make(BlobReconciler::class) : null,
            auditLogger: $app->bound(AuditLogger::class) ? $app->make(AuditLogger::class) : null,
        ));
    }
}
