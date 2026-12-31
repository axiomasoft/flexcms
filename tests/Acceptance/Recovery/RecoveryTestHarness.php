<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Dam\Dam\SqlAssetManager;
use Flex\Dam\Processing\GdDriver;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Dam\Revocation\TombstoneReplayer;
use Flex\Dam\Security\SvgSanitizer;
use Flex\Dam\Security\UploadSecurityInspector;
use Flex\Foundation\Context\Contracts\ControlStoreIsolation;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\ScopeControlSchema;
use Flex\Foundation\Context\Laravel\ScopeOptions;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\System\Control\IndependentControlStore;
use Flex\System\Recovery\RestrictionJournal;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\TrustKey;
use Flex\Trust\Verify\Data\TrustRoots;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Contracts\Observability\MetricsRecorder;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Database\WriteScope;
use Vaulter\Media\Cas\BlobLock;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Media\Cas\BlobStore;
use Vaulter\Media\Cas\FlysystemStorageDriver;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Schema\IdStrategyResolver;

/**
 * Dual-cluster PG 17 harness (`pg-app` :55431 + `pg-control` :55432) for J8-A and J8-B recovery tests.
 * Uses pure platform/CMS tables and `core/outbox` (`sys_outbox_events` / `sys_outbox_receipts`).
 */
abstract class RecoveryTestHarness extends TestCase
{
    public const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    public const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    public const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    public const string DEPLOYMENT_ID = 'dep-j10-test';

    public const string ACCOUNT_ID = 'acc-j10-test';

    public const string BINDING_ID = 'bind-j10-01';

    public const string ACCOUNT_INCARNATION = 'inc-j10-01';

    public const string EPOCH_1 = '1111111111111111111111111111111111111111111111111111111111111111';

    public const string EPOCH_2 = '2222222222222222222222222222222222222222222222222222222222222222';

    public const string KEY_ID = 'cms-s1-v1';

    public const string SEND_SECRET = 'send-secret-distinct-alpha-012345';

    public const string REPLY_SECRET = 'reply-secret-distinct-beta-678901';

    public const string SOURCE = 'i1/s1/cms';

    protected string $appSchema = '';

    protected string $controlSchema = '';

    protected string $workDir = '';

    protected ?Application $appInstance = null;

    protected ?Container $previousContainer = null;

    protected ?DatabaseScopeControl $scopeControl = null;

    protected ?TrustRoots $trustRoots = null;

    protected ?string $releaseSecretKey = null;

    /** @var array{php: string, laravel: int, postgresql: int, os: string, architecture: string} */
    protected array $platform = [
        'php' => '8.5',
        'laravel' => 13,
        'postgresql' => 17,
        'os' => 'linux',
        'architecture' => 'x86_64',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $suffix = bin2hex(random_bytes(4));
        $this->appSchema = 'p11_app_'.$suffix;
        $this->controlSchema = 'p11_ctrl_'.$suffix;
        $this->workDir = sys_get_temp_dir().'/flexcms_p11_j10_'.$suffix;
        mkdir($this->workDir.'/objects', 0700, true);
        mkdir($this->workDir.'/releases', 0700, true);
        mkdir($this->workDir.'/c10', 0700, true);
        mkdir($this->workDir.'/state', 0700, true);

        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $this->releaseSecretKey = sodium_crypto_sign_secretkey($kp);
        $this->trustRoots = new TrustRoots(
            version: 1,
            rootKid: 'rel-2026-01',
            rootPublicKeyB64: $pubB64,
            trustSetDigest: str_repeat('a', 64),
            keys: [new TrustKey('rel-2026-01', 'flexcms', 'release.v1', $pubB64, 'release')],
        );

        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        $this->appInstance = $app;

        $appPg = TestEnvironment::pgConnectionConfig('app');
        $appPg['search_path'] = $this->appSchema.',public';
        $ctrlPg = TestEnvironment::pgConnectionConfig('control');
        $ctrlPg['search_path'] = $this->controlSchema;

        $app->singleton('config', fn (): Repository => new Repository([
            'app' => ['env' => 'testing', 'debug' => true, 'locale' => 'ru', 'key' => 'base64:'.base64_encode(str_repeat('r', 32))],
            'database' => [
                'default' => 'pgsql',
                'connections' => ['pgsql' => $appPg, 'control' => $ctrlPg],
                'migrations' => 'migrations',
            ],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]]],
            'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $this->workDir.'/objects', 'throw' => false]]],
            'vaulter' => ['database' => ['connection' => 'pgsql', 'prefix' => 'v_']],
            'vaulter-media' => ['disk' => 'local', 'dedup' => ['scope' => 'tenant'], 'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0]],
        ]));

        $app->register(EventServiceProvider::class);
        $app->register(FilesystemServiceProvider::class);
        $app->register(DatabaseServiceProvider::class);
        $app->register(CacheServiceProvider::class);
        $app->singleton(Factory::class, static fn (Application $a): FilesystemManager => $a->make('filesystem'));

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->boot();

        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appConn->statement("CREATE SCHEMA {$this->appSchema}");
        $appConn->statement('CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA public');
        $appConn->statement("SET search_path TO {$this->appSchema}, public");
        $ctrlConn->statement("CREATE SCHEMA {$this->controlSchema}");
        $ctrlConn->statement("SET search_path TO {$this->controlSchema}");

        // Install real CoreX scope control schema on independent pg-control cluster
        ScopeControlSchema::install($ctrlConn);

        // Run real platform & CMS migrations on pg-app cluster
        $migrator = new Migrator(
            new DatabaseMigrationRepository($app->make('db'), 'migrations'),
            $app->make('db'),
            new Filesystem,
            $app->make('events'),
        );
        $migrator->getRepository()->createRepository();
        $migrator->run([
            $root.'/core/identity/database/migrations',
            $root.'/core/trust/database/migrations',
            $root.'/core/setup/database/migrations',
            $root.'/core/system/database/migrations/tenant',
            $root.'/packages/site/database/migrations',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations',
            $root.'/core/dam/database/migrations/tenant',
            $root.'/packages/media/database/migrations',
        ]);
        (new ClassicOutboxSchema)->install($appConn);

        // Wire DatabaseScopeControl against pg-control cluster
        $clock = $this->clock();
        $codec = new class implements DataScopeCodec
        {
            public function encode(DataScope $scope): array
            {
                return [
                    'deploymentId' => $scope->deploymentId,
                    'accountId' => $scope->accountId,
                    'workspaceId' => $scope->workspaceId,
                    'bindingId' => $scope->bindingId,
                    'bindingGeneration' => $scope->bindingGeneration,
                    'accountIncarnation' => $scope->accountIncarnation,
                    'restoreEpoch' => $scope->restoreEpoch,
                    'principalKind' => $scope->principalKind,
                    'principalId' => $scope->principalId,
                ];
            }

            public function decode(array $payload): DataScope
            {
                return new DataScope(
                    deploymentId: (string) $payload['deploymentId'],
                    accountId: (string) $payload['accountId'],
                    workspaceId: isset($payload['workspaceId']) ? (string) $payload['workspaceId'] : null,
                    bindingId: (string) $payload['bindingId'],
                    bindingGeneration: (int) $payload['bindingGeneration'],
                    accountIncarnation: (string) $payload['accountIncarnation'],
                    restoreEpoch: (string) $payload['restoreEpoch'],
                    principalKind: (string) $payload['principalKind'],
                    principalId: (string) $payload['principalId'],
                );
            }
        };
        $appInfo = $this->clusterIdentity($appConn);
        $ctrlInfo = $this->clusterIdentity($ctrlConn);
        $topoFile = $this->workDir.'/topology.json';
        file_put_contents($topoFile, json_encode([
            'deploymentId' => self::DEPLOYMENT_ID,
            'app' => ['systemIdentifier' => $appInfo['id'], 'database' => $appInfo['db'], 'recoveryGroup' => 'rg-app-01'],
            'control' => ['systemIdentifier' => $ctrlInfo['id'], 'database' => $ctrlInfo['db'], 'recoveryGroup' => 'rg-control-01'],
        ], JSON_THROW_ON_ERROR));
        $isolation = new class($topoFile) implements ControlStoreIsolation
        {
            public function __construct(private readonly string $path) {}

            public function verify(ConnectionInterface $control, string $deploymentId): void
            {
                (new IndependentControlStore($this->path))->verify($control, $deploymentId);
            }
        };
        $this->scopeControl = new DatabaseScopeControl(
            $app->make('db'),
            new ScopeOptions(self::DEPLOYMENT_ID, 'control', [], []),
            $codec,
            $clock,
            $isolation,
        );
        $this->scopeControl->register(self::ACCOUNT_ID, new PhysicalBinding(
            self::DEPLOYMENT_ID,
            self::BINDING_ID,
            1,
            self::ACCOUNT_INCARNATION,
            self::EPOCH_1,
            'open',
            1,
        ));

        $this->seedInstallation();
    }

    protected function tearDown(): void
    {
        foreach (['FLEXCMS_RESTORE_EPOCH', 'FLEXCMS_PRIVATE_DIR', 'FLEXCMS_CLOSED_POOL'] as $envName) {
            putenv($envName);
        }
        if ($this->appInstance instanceof Application) {
            try {
                $appConn = DB::connection('pgsql');
                if ($appConn->transactionLevel() > 0) {
                    $appConn->rollBack();
                }
                if ($this->appSchema !== '') {
                    $appConn->statement('SET search_path TO public');
                    $appConn->statement("DROP SCHEMA IF EXISTS {$this->appSchema} CASCADE");
                }
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
            try {
                $ctrlConn = DB::connection('control');
                if ($ctrlConn->transactionLevel() > 0) {
                    $ctrlConn->rollBack();
                }
                if ($this->controlSchema !== '') {
                    $ctrlConn->statement('SET search_path TO public');
                    $ctrlConn->statement("DROP SCHEMA IF EXISTS {$this->controlSchema} CASCADE");
                }
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
        }
        $this->removeDir($this->workDir);
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    protected function app(): Application
    {
        return $this->appInstance ?? throw new \LogicException;
    }

    protected function scopeControl(): DatabaseScopeControl
    {
        return $this->scopeControl ?? throw new \LogicException;
    }

    protected function trustRoots(): TrustRoots
    {
        return $this->trustRoots ?? throw new \LogicException;
    }

    protected function accountRef(): AccountRef
    {
        return new AccountRef(self::ACCOUNT_ID, 'boxed', 'active', [], []);
    }

    protected function siteContext(string $epoch = self::EPOCH_1): ExecutionContext
    {
        return new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $epoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    protected function clock(): ClockInterface
    {
        return new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-30T00:00:00Z', new DateTimeZone('UTC'));
            }
        };
    }

    /**
     * @param  array{0: int, 1: int}  $readRange
     * @param  array{0: int, 1: int}  $writeRange
     * @return array{treeDir: string, manifestPath: string, schemaPlanDigest: string}
     */
    protected function createSignedRelease(
        string $releaseId,
        int $sequence,
        array $readRange = [1, 2],
        array $writeRange = [1, 2],
        string $migrationContent = '<?php return true;',
        string $profile = 'cms',
    ): array {
        $attemptDir = $this->workDir.'/releases/'.$releaseId;
        $treeDir = $attemptDir.'/tree';
        foreach (['vendor', 'bootstrap', 'public/build', 'database/migrations'] as $sub) {
            mkdir($treeDir.'/'.$sub, 0755, true);
        }

        $migRel = 'database/migrations/0001_init.php';
        $files = [
            'vendor/autoload.php' => '<?php // '.$releaseId,
            'artisan' => '<?php // artisan '.$releaseId,
            'composer.lock' => '{"packages":[]}',
            'pnpm-lock.yaml' => 'lockfileVersion: 9',
            'bootstrap/plan.json' => '{"release":"'.$releaseId.'"}',
            'bootstrap/registry.json' => '{"modules":[]}',
            'public/build/manifest.json' => '{"assets":[]}',
            $migRel => $migrationContent,
        ];
        foreach ($files as $rel => $content) {
            file_put_contents($treeDir.'/'.$rel, $content);
        }

        $migSha = (string) hash_file('sha256', $treeDir.'/'.$migRel);
        $schemaPlan = CanonicalJson::encode(['migrations' => [$migRel => $migSha]]);
        file_put_contents($treeDir.'/bootstrap/schema-plan.json', $schemaPlan);
        $files['bootstrap/schema-plan.json'] = $schemaPlan;

        $expandedSize = 0;
        foreach ($files as $content) {
            $expandedSize += strlen($content);
        }
        $schemaPlanDigest = hash('sha256', $schemaPlan);

        $payload = CanonicalJson::encode([
            'format' => 'release.v1',
            'issuer' => 'flexcms',
            'kid' => 'rel-2026-01',
            'product' => 'flexcms',
            'profile' => $profile,
            'releaseId' => $releaseId,
            'sequence' => $sequence,
            'sourceCommit' => str_repeat('c', 40),
            'packageSetDigest' => hash('sha256', $files['bootstrap/plan.json']),
            'composerLockDigest' => hash('sha256', $files['composer.lock']),
            'pnpmLockDigest' => hash('sha256', $files['pnpm-lock.yaml']),
            'assetsDigest' => hash('sha256', $files['public/build/manifest.json']),
            'registryDigest' => hash('sha256', $files['bootstrap/registry.json']),
            'schemaPlanDigest' => $schemaPlanDigest,
            'platform' => $this->platform,
            'readRange' => $readRange,
            'writeRange' => $writeRange,
            'artifactDigest' => str_repeat('d', 64),
            'size' => 1024,
            'expandedSize' => $expandedSize,
            'expiresAt' => '2028-12-30T00:00:00Z',
        ]);

        $secret = $this->releaseSecretKey ?? throw new \LogicException;
        assert($secret !== '');
        $sig = base64_encode(sodium_crypto_sign_detached("flexcms/release.v1\x00".$payload, $secret));
        $envelope = CanonicalJson::encode([
            'format' => 'release.v1',
            'kid' => 'rel-2026-01',
            'payloadB64' => base64_encode($payload),
            'signatureB64' => $sig,
        ]);
        $manifestPath = $attemptDir.'/manifest.json';
        file_put_contents($manifestPath, $envelope);

        return [
            'treeDir' => $treeDir,
            'manifestPath' => $manifestPath,
            'schemaPlanDigest' => $schemaPlanDigest,
        ];
    }

    /**
     * Publishes a canonical EventEnvelope into `sys_outbox_events` via `ClassicOutboxDriver`.
     *
     * @return array{entityId: string, eventId: string, payloadSha256: string}
     */
    protected function publishDomainEvent(string $eventType, string $entityId, string $restoreEpoch = self::EPOCH_1): array
    {
        $conn = DB::connection('pgsql');
        $eventId = (string) Str::uuid7();
        $payload = [
            'source' => self::SOURCE,
            'eventId' => $eventId,
            'entityId' => $entityId,
            'restoreEpoch' => $restoreEpoch,
        ];
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        $digest = JcsDigest::ofCanonical($canonical)->value;
        $envelope = new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'flexcms.recovery-test',
            routingScope: 'intra_account',
            accountId: self::TENANT_ID,
            scopeId: self::SITE_ID,
            originScopeType: 'site',
            originScopeId: self::SITE_ID,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'site:'.self::SITE_ID,
            orderingSeq: 1,
            revision: 0,
            payloadSha256: $digest,
            traceparent: null,
            causationId: null,
            correlationId: $entityId,
            payload: $payload,
        );

        $driver = new ClassicOutboxDriver;
        $conn->transaction(static fn (ConnectionInterface $tx): OutboxPublishReceipt => $driver->publish($tx, $envelope));

        return ['entityId' => $entityId, 'eventId' => $eventId, 'payloadSha256' => $digest];
    }

    protected function outboxDriver(): ClassicOutboxDriver
    {
        return new ClassicOutboxDriver;
    }

    protected function assetManager(): SqlAssetManager
    {
        $conn = DB::connection('pgsql');
        self::assertInstanceOf(Connection::class, $conn);
        $dbOptions = new DatabaseOptions(connection: 'pgsql', tablePrefix: 'v_');
        $this->app()->instance(DatabaseOptions::class, $dbOptions);
        $this->app()->instance(WriteScope::class, new WriteScope($dbOptions));
        $vaulterDb = new VaulterDatabase($dbOptions, $this->app()->make('db'), $this->app());
        $this->app()->instance(VaulterDatabase::class, $vaulterDb);
        $mediaOptions = MediaOptions::fromArray(['disk' => 'local', 'dedup' => ['scope' => 'tenant'], 'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0]], 'vaulter-media');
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
        $this->app()->instance(MetricsRecorder::class, $metrics);
        $storageDriver = new FlysystemStorageDriver($mediaOptions);
        $contentStore = new Sha256ContentStore($storageDriver, static fn (): null => null);
        $blobLock = new BlobLock($vaulterDb);
        $blobRepo = new BlobStoreRepository($mediaOptions, $blobLock, $vaulterDb);
        $idStrategy = new IdStrategyResolver(IdsOptions::fromArray([]));
        $pinStore = new BlobPinStore($vaulterDb, $blobLock, $blobRepo, $contentStore, $dbOptions, $idStrategy, $mediaOptions);
        $blobStore = new BlobStore($contentStore, $blobLock, $blobRepo, $vaulterDb, $mediaOptions, static fn (): null => null);

        return new SqlAssetManager($conn, $vaulterDb, $blobStore, $pinStore, new UploadSecurityInspector, new SvgSanitizer, new GdDriver, $this->clock());
    }

    protected function revoker(): RevokeAsset
    {
        return new RevokeAsset(DB::connection('pgsql'), $this->clock(), $this->app()->make(Dispatcher::class));
    }

    protected function tombstoneReplayer(): TombstoneReplayer
    {
        return new TombstoneReplayer(DB::connection('pgsql'), $this->clock());
    }

    protected function journal(): RestrictionJournal
    {
        return new RestrictionJournal($this->workDir.'/c10', str_repeat('s', 32));
    }

    /** @return array{db: string, id: string} */
    protected function clusterIdentity(ConnectionInterface $connection): array
    {
        $row = $connection->selectOne('SELECT current_database() AS db, system_identifier::text AS id FROM pg_control_system()');
        self::assertIsObject($row);
        self::assertTrue(property_exists($row, 'db') && is_string($row->db));
        self::assertTrue(property_exists($row, 'id') && is_string($row->id));

        return ['db' => $row->db, 'id' => $row->id];
    }

    protected function currentLsn(ConnectionInterface $connection): string
    {
        $row = $connection->selectOne('SELECT pg_current_wal_flush_lsn()::text AS lsn');
        self::assertIsObject($row);
        self::assertTrue(property_exists($row, 'lsn') && is_string($row->lsn));

        return $row->lsn;
    }

    /** @return array<string, mixed> */
    protected function loadRecoveryGoldenVector(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/golden-vectors/recovery-and-sitebundle.json');
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    protected function makeJpeg(): string
    {
        $img = imagecreatetruecolor(64, 64);
        self::assertNotFalse($img);
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    private function seedInstallation(): void
    {
        $now = '2026-12-30T00:00:00+00:00';
        DB::table('sys_installations')->insert([
            'installation_id' => self::INSTALL_ID,
            'edition' => 'cms',
            'activation_id' => (string) Str::uuid7(),
            'deployment_id' => self::DEPLOYMENT_ID,
            'account_id' => self::ACCOUNT_ID,
            'binding_id' => self::BINDING_ID,
            'binding_generation' => 1,
            'account_incarnation' => self::ACCOUNT_INCARNATION,
            'restore_epoch' => self::EPOCH_1,
            'desired_release' => 'b0',
            'active_release' => 'b0',
            'stage' => 'ready',
            'restriction_position' => 0,
            'restriction_digest' => null,
            'updated_at' => $now,
        ]);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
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

final class SignedInMemoryReceiver
{
    public int $postRequests = 0;

    public int $getRequests = 0;

    /** @var array<string, array{eventId: string, orderId: string, receiptId: string, eventSha256: string}> */
    public array $receipts = [];

    public function seedExternalReceipt(string $eventId, string $entityId, string $eventSha256): string
    {
        $receiptId = (string) Str::uuid7();
        $this->receipts[$eventId] = [
            'eventId' => $eventId,
            'orderId' => $entityId,
            'receiptId' => $receiptId,
            'eventSha256' => $eventSha256,
        ];

        return $receiptId;
    }

    /** @return array{eventId: string, orderId: string, receiptId?: string, epoch?: string, status: string, code?: string} */
    public function reconcile(string $eventId, string $entityId, string $epoch): array
    {
        $this->getRequests++;
        $rec = $this->receipts[$eventId] ?? null;
        if ($rec === null || $rec['orderId'] !== $entityId) {
            return ['eventId' => $eventId, 'orderId' => $entityId, 'status' => 'missing', 'code' => 'missing_receipt'];
        }

        return [
            'eventId' => $eventId,
            'orderId' => $entityId,
            'receiptId' => $rec['receiptId'],
            'epoch' => $epoch,
            'status' => 'delivered',
        ];
    }
}
