<?php

declare(strict_types=1);

namespace FlexCMS\Dam;

use FlexCMS\Dam\Console\ReplayTombstonesCommand;
use FlexCMS\Dam\Contracts\AssetConversionResolver;
use FlexCMS\Dam\Contracts\AssetManager;
use FlexCMS\Dam\Contracts\AssetUsageProvider;
use FlexCMS\Dam\Contracts\DeletionBlocker;
use FlexCMS\Dam\Contracts\ImageProcessor;
use FlexCMS\Dam\Dam\AssetUrlBuilder;
use FlexCMS\Dam\Dam\SqlAssetManager;
use FlexCMS\Dam\Dam\SqlConversionResolver;
use FlexCMS\Dam\Gc\CompositeDeletionBlocker;
use FlexCMS\Dam\Gc\FiveStageGarbageCollector;
use FlexCMS\Dam\Internal\Commands\SweepMediaOperations;
use FlexCMS\Dam\Internal\Jobs\ConvertMedia;
use FlexCMS\Dam\Internal\Jobs\PurgeMedia;
use FlexCMS\Dam\Internal\Support\MediaConfigSection;
use FlexCMS\Dam\Laravel\MediaBindingsRegistrar;
use FlexCMS\Dam\Processing\GdDriver;
use FlexCMS\Dam\Processing\ImgproxyDriver;
use FlexCMS\Dam\Processing\VipsDriver;
use FlexCMS\Dam\Revocation\RevokeAsset;
use FlexCMS\Dam\Revocation\TombstoneReplayer;
use FlexCMS\Dam\Security\SvgSanitizer;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use FlexCMS\Foundation\Audit\Contracts\AuditLogger;
use FlexCMS\Foundation\Context\Laravel\WorkQueueHandlers;
use Illuminate\Console\Events\ArtisanStarting;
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

        $this->mergeConfigFrom(__DIR__.'/../config/corex-media.php', 'corex-media');

        $this->configureVaulterContentScanner();

        $this->registerDamServices();

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }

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
    }

    private function configureVaulterContentScanner(): void
    {
        $config = $this->app->make(Repository::class);
        $raw = $config->get('corex-media.scanner', []);
        $scannerConfig = is_array($raw) ? $raw : [];

        if ($config->get('vaulter-media.scan.scanner') === null) {
            $driver = is_string($scannerConfig['driver'] ?? null) ? $scannerConfig['driver'] : 'clamav';
            $scannerClass = match (true) {
                $driver === 'clamav' => ClamAvContentScanner::class,
                class_exists($driver) && is_a($driver, ContentScanner::class, true) => $driver,
                default => ClamAvContentScanner::class,
            };
            $config->set('vaulter-media.scan.scanner', $scannerClass);
        }

        $this->app->singleton(ClamAvContentScanner::class, static function (Application $app): ClamAvContentScanner {
            $rawConfig = $app->make(Repository::class)->get('corex-media.scanner', []);
            $cfg = is_array($rawConfig) ? $rawConfig : [];
            $endpoint = is_string($cfg['endpoint'] ?? null)
                ? $cfg['endpoint']
                : 'unix:///run/clamav/clamd.ctl';
            $timeout = isset($cfg['timeout_seconds']) && is_int($cfg['timeout_seconds'])
                ? $cfg['timeout_seconds']
                : 60;

            return new ClamAvContentScanner(endpoint: $endpoint, timeoutSeconds: $timeout);
        });
    }

    private function registerDamServices(): void
    {
        $this->app->singleton(AssetUrlBuilder::class);
        $this->app->singleton(SvgSanitizer::class);
        $this->app->singleton(UploadSecurityInspector::class);

        $this->app->singleton(GdDriver::class, static function (Application $app): GdDriver {
            $config = $app->make(Repository::class);
            $maxMp = $config->get('corex-media.max_megapixels', 50);
            $maxDim = $config->get('corex-media.max_dimension', 12_000);
            $maxCh = $config->get('corex-media.max_channels', 5);

            return new GdDriver(
                inspector: $app->make(UploadSecurityInspector::class),
                maxMegapixels: is_int($maxMp) ? $maxMp : 50,
                maxDimension: is_int($maxDim) ? $maxDim : 12_000,
                maxChannels: is_int($maxCh) ? $maxCh : 5,
            );
        });

        $this->app->bind(ImageProcessor::class, static function (Application $app): ImageProcessor {
            $config = $app->make(Repository::class);
            $driver = $config->get('corex-media.processing.driver', 'gd');
            $maxMp = $config->get('corex-media.max_megapixels', 50);
            $maxDim = $config->get('corex-media.max_dimension', 12_000);
            $maxCh = $config->get('corex-media.max_channels', 5);
            $mp = is_int($maxMp) ? $maxMp : 50;
            $dim = is_int($maxDim) ? $maxDim : 12_000;
            $ch = is_int($maxCh) ? $maxCh : 5;

            if ($driver === 'vips') {
                $bin = $config->get('corex-media.processing.vips_binary', 'vips');

                return new VipsDriver(
                    vipsBinary: is_string($bin) && $bin !== '' ? $bin : 'vips',
                    inspector: $app->make(UploadSecurityInspector::class),
                    maxMegapixels: $mp,
                    maxDimension: $dim,
                    maxChannels: $ch,
                );
            }

            if ($driver === 'imgproxy') {
                $baseUrl = $config->get('corex-media.processing.imgproxy.base_url', '');
                $keyHex = $config->get('corex-media.processing.imgproxy.key_hex', '');
                $saltHex = $config->get('corex-media.processing.imgproxy.salt_hex', '');

                return new ImgproxyDriver(
                    baseUrl: is_string($baseUrl) ? $baseUrl : '',
                    keyHex: is_string($keyHex) ? $keyHex : '',
                    saltHex: is_string($saltHex) ? $saltHex : '',
                    inspector: $app->make(UploadSecurityInspector::class),
                    maxMegapixels: $mp,
                    maxDimension: $dim,
                    maxChannels: $ch,
                );
            }

            return $app->make(GdDriver::class);
        });

        $this->app->scoped(AssetConversionResolver::class, static fn (Application $app): SqlConversionResolver => new SqlConversionResolver(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));

        $this->app->scoped(AssetManager::class, static function (Application $app): SqlAssetManager {
            $config = $app->make(Repository::class);
            $scanOnUpload = (bool) $config->get('corex-media.scanner.enabled_on_upload', false);
            $maxBytes = $config->get('corex-media.max_upload_bytes', 10_485_760);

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
                maxUploadBytes: is_int($maxBytes) ? $maxBytes : 10_485_760,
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
