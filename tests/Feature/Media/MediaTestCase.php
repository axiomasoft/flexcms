<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Dam\Dam\SqlAssetManager;
use FlexCMS\Dam\Processing\GdDriver;
use FlexCMS\Dam\Revocation\RevokeAsset;
use FlexCMS\Dam\Revocation\TombstoneReplayer;
use FlexCMS\Dam\Security\SvgSanitizer;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Database\WriteScope;
use Vaulter\Media\Cas\BlobGarbageCollector;
use Vaulter\Media\Cas\BlobLock;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Media\Cas\BlobReconciler;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore as BlobStoreContract;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Schema\IdStrategyResolver;

abstract class MediaTestCase extends TestCase
{
    protected string $schema = '';

    protected string $storageDir = '';

    protected ?Application $app = null;

    protected ?Capsule $capsule = null;

    protected string $installationId = '01950000-0000-7000-8000-000000000001';

    protected string $tenantId = '01950000-0000-7000-8000-000000000010';

    protected string $siteAId = '01950000-0000-7000-8000-000000000100';

    protected string $siteBId = '01950000-0000-7000-8000-000000000200';

    protected string $restoreEpoch = '0000000000000000000000000000000000000000000000000000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p05_media_'.bin2hex(random_bytes(4));
        $this->storageDir = sys_get_temp_dir().'/flexcms_p05_'.bin2hex(random_bytes(4));
        mkdir($this->storageDir, 0700, true);

        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        $this->app = $app;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $app->singleton('config', fn (): Repository => new Repository([
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => TestEnvironment::pgConnectionConfig('app'),
                ],
            ],
            'filesystems' => [
                'default' => 'local',
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $this->storageDir,
                        'throw' => false,
                    ],
                ],
            ],
            'vaulter' => [
                'database' => [
                    'connection' => 'pgsql',
                    'prefix' => 'v_',
                ],
            ],
            'vaulter-media' => [
                'disk' => 'local',
                'dedup' => ['scope' => 'tenant'],
                'gc' => [
                    'grace_hours' => 0,
                    'orphan_grace_hours' => 0,
                ],
            ],
        ]));

        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance(\Illuminate\Contracts\Events\Dispatcher::class, $events);
        $app->singleton('filesystem', static fn (Application $a): FilesystemManager => new FilesystemManager($a));
        $app->singleton(Factory::class, static fn (Application $a): FilesystemManager => $a->make('filesystem'));

        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        Model::clearBootedModels();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('pgsql')->getSchemaBuilder());
        $app->instance('db.connection', $capsule->getConnection('pgsql'));
        $app->instance(ConnectionInterface::class, $capsule->getConnection('pgsql'));
        $app->instance(DatabaseManager::class, $capsule->getDatabaseManager());
        $this->capsule = $capsule;

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, public, pg_temp");

        // Bind Vaulter minimal services over the isolated PG17 schema.
        $dbOptions = new DatabaseOptions(connection: 'pgsql', tablePrefix: 'v_');
        $app->instance(DatabaseOptions::class, $dbOptions);
        $app->instance(WriteScope::class, new WriteScope($dbOptions));
        $vaulterDb = new VaulterDatabase($dbOptions, $capsule->getDatabaseManager(), $app);
        $app->instance(VaulterDatabase::class, $vaulterDb);
        $mediaOptions = MediaOptions::fromArray([
            'disk' => 'local',
            'dedup' => ['scope' => 'tenant'],
            'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0],
        ], 'vaulter-media');
        $app->instance(MediaOptions::class, $mediaOptions);
        $app->instance('vaulter.dedup_scope', 'tenant');
        $metrics = new class implements MetricsRecorder
        {
            public function counter(string $name, int|float $amount = 1, array $labels = []): void {}

            public function gauge(string $name, int|float $value, array $labels = []): void {}

            public function histogram(string $name, int|float $value, array $labels = []): void {}

            public function timing(string $name, callable $operation, array $labels = []): mixed
            {
                return $operation();
            }
        };
        $app->instance(MetricsRecorder::class, $metrics);
        $storageDriver = new FlysystemStorageDriver($mediaOptions);
        $app->instance(StorageDriver::class, $storageDriver);
        $contentStore = new Sha256ContentStore($storageDriver, static fn (): null => null);
        $app->instance(ContentStore::class, $contentStore);
        $blobLock = new BlobLock($vaulterDb);
        $blobRepo = new BlobStoreRepository($mediaOptions, $blobLock, $vaulterDb);
        $idsOptions = IdsOptions::fromArray([]);
        $app->instance(IdsOptions::class, $idsOptions);
        $idStrategy = new IdStrategyResolver($idsOptions);
        $app->instance(IdStrategyResolver::class, $idStrategy);
        $pinStore = new BlobPinStore($vaulterDb, $blobLock, $blobRepo, $contentStore, $dbOptions, $idStrategy, $mediaOptions);
        $app->instance(BlobPinStore::class, $pinStore);
        $app->instance(BlobPins::class, $pinStore);
        $blobStore = new BlobStore($contentStore, $blobLock, $blobRepo, $vaulterDb, $mediaOptions, static fn (): null => null);
        $app->instance(BlobStoreContract::class, $blobStore);
        $app->instance(BlobStore::class, $blobStore);
        $reconciler = new BlobReconciler($contentStore, $blobRepo, $pinStore, $blobLock, $metrics, $vaulterDb, $mediaOptions);
        $app->instance(BlobReconciler::class, $reconciler);
        $blobGc = new BlobGarbageCollector($contentStore, $blobLock, $blobRepo, $pinStore, $metrics, $vaulterDb, $mediaOptions);
        $app->instance(BlobGarbageCollector::class, $blobGc);

        $clock = new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-29T18:00:00Z', new DateTimeZone('UTC'));
            }
        };
        $app->instance(ClockInterface::class, $clock);

        // Run real Vaulter + CoreX Media + FlexCMS Media migrations inside the isolated PG17 schema.
        $this->runMigrations([
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000101_create_v_blobs_table.php',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000102_create_v_blob_references_table.php',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations/0001_01_01_000103_add_wrapped_dek_to_v_blobs_table.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100010_create_med_files.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100020_create_med_relations.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100030_create_med_operations.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100040_create_med_conversions.php',
            $root.'/core/dam/database/migrations/tenant/2026_10_01_100995_add_lookup_indexes.php',
            $root.'/core/dam/database/migrations/tenant/2026_12_30_100100_create_med_dam_tables.php',
            $root.'/packages/media/database/migrations/2026_12_30_000100_create_cms_med_tables.php',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('pgsql');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        if ($this->storageDir !== '' && is_dir($this->storageDir)) {
            $this->removeDir($this->storageDir);
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    protected function conn(): ConnectionInterface
    {
        self::assertInstanceOf(Capsule::class, $this->capsule);

        return $this->capsule->getConnection('pgsql');
    }

    protected function app(): Application
    {
        self::assertInstanceOf(Application::class, $this->app);

        return $this->app;
    }

    protected function ctx(string $siteId, string $locale = 'ru'): ExecutionContext
    {
        return new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $this->tenantId,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($this->tenantId, 'site', $siteId),
            locale: $locale,
            channel: 'web',
            restoreEpoch: $this->restoreEpoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    protected function assetManager(): SqlAssetManager
    {
        return new SqlAssetManager(
            connection: $this->conn(),
            vaulterDatabase: $this->app()->make(VaulterDatabase::class),
            blobStore: $this->app()->make(BlobStoreContract::class),
            blobPins: $this->app()->make(BlobPins::class),
            inspector: new UploadSecurityInspector,
            svgSanitizer: new SvgSanitizer,
            imageProcessor: new GdDriver,
            clock: $this->app()->make(ClockInterface::class),
        );
    }

    protected function revoker(): RevokeAsset
    {
        return new RevokeAsset(
            connection: $this->conn(),
            clock: $this->app()->make(ClockInterface::class),
            events: $this->app()->make(\Illuminate\Contracts\Events\Dispatcher::class),
        );
    }

    protected function replayer(): TombstoneReplayer
    {
        return new TombstoneReplayer(
            connection: $this->conn(),
            clock: $this->app()->make(ClockInterface::class),
        );
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    protected function makeJpeg(int $width = 400, int $height = 300, int $exifOrientation = 1): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertNotFalse($img);
        $bg = imagecolorallocate($img, 30, 80, 160);
        if ($bg !== false) {
            imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
        }
        ob_start();
        imagejpeg($img, null, 85);
        $jpeg = (string) ob_get_clean();

        if ($exifOrientation > 1) {
            // Minimal TIFF header (little-endian 'II') with 1 IFD0 entry: Orientation tag 0x0112.
            $tiff = 'II'.pack('vV', 42, 8)
                .pack('v', 1)
                .pack('vvVV', 0x0112, 3, 1, $exifOrientation)
                .pack('V', 0);
            $app1Payload = "Exif\0\0".$tiff;
            $app1 = "\xFF\xE1".pack('n', strlen($app1Payload) + 2).$app1Payload;
            $jpeg = substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
        }

        return $jpeg;
    }

    /** @param list<string> $paths */
    private function runMigrations(array $paths): void
    {
        foreach ($paths as $path) {
            $migration = require $path;
            self::assertIsObject($migration);
            self::assertTrue(method_exists($migration, 'up'));
            $migration->up();
        }
    }

    private function removeDir(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
