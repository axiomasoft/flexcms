<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use Commerz\Catalog\CatalogServiceProvider;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\CommerzServiceProvider;
use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\InventoryServiceProvider;
use Commerz\Inventory\Items\Data\CreateStockItem;
use Commerz\Inventory\Items\Data\LinkSellable;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Data\ReceiveStock;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\Prices\Data\SetPrice;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\SetTaxRate;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Sales\SalesServiceProvider;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\Methods\Data\CreateMethod;
use Commerz\Shipping\Methods\Data\ZoneRate;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Commerz\Shipping\Rates\Data\RateSpec;
use Commerz\Shipping\ShippingServiceProvider;
use Commerz\Shipping\Zones\Data\CreateZone;
use Commerz\Shipping\Zones\Data\ZoneMember;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Dam\Dam\SqlAssetManager;
use FlexCMS\Dam\Processing\GdDriver;
use FlexCMS\Dam\Revocation\RevokeAsset;
use FlexCMS\Dam\Revocation\TombstoneReplayer;
use FlexCMS\Dam\Security\SvgSanitizer;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use FlexCMS\Foundation\Context\Contracts\ControlStoreIsolation;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\PhysicalBinding;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Foundation\Context\Laravel\ScopeControlSchema;
use FlexCMS\Foundation\Context\Laravel\ScopeOptions;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\System\Control\IndependentControlStore;
use FlexCMS\System\Recovery\RestrictionJournal;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexStore\Core\Contracts\StoreInstallationProvider;
use FlexStore\Core\Data\DemoRefs;
use FlexStore\Core\Events\ExchangeTransport;
use FlexStore\Core\Events\OrderPlacedConsumer;
use FlexStore\Core\Events\OutboxDispatcher;
use FlexStore\Core\Events\SignedExchange;
use FlexStore\Core\StoreCoreServiceProvider;
use FlexStore\Core\Support\StrictJson;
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

    public const string KEY_ID = 'store-s1-v1';

    public const string SEND_SECRET = 'send-secret-distinct-alpha-012345';

    public const string REPLY_SECRET = 'reply-secret-distinct-beta-678901';

    public const string SOURCE = 'i1/s1/retail';

    public const string SCOPE_REF = 's1';

    protected const int UNIT_PRICE_MINOR = 149900;

    protected string $appSchema = '';

    protected string $controlSchema = '';

    protected string $workDir = '';

    protected ?Application $appInstance = null;

    protected ?Container $previousContainer = null;

    protected ?DatabaseScopeControl $scopeControl = null;

    protected ?TrustRoots $trustRoots = null;

    protected ?string $releaseSecretKey = null;

    protected ?ChannelId $channelId = null;

    protected ?SellableRef $sellableRef = null;

    protected ?DemoRefs $demoRefs = null;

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
            'commerz' => ['connection' => 'pgsql', 'table_prefix' => 'cmz_', 'stock' => 'inventory'],
            'commerz-sales' => ['checkout' => ['require_delivery' => true, 'multi_seller_split' => false], 'orders' => ['payment_due_minutes' => null]],
            'store' => [
                'testMode' => true,
                'sandbox_mode' => true,
                'salesOpen' => true,
                'store' => 'shop1',
                'seller' => 'seller1',
                'channel' => 'retail',
                'currency' => 'RUB',
                'locale' => 'ru',
                'default_locale' => 'ru',
                'sku' => 'J10-MUG',
                'slug' => 'shop/cup',
                'pickup' => ['provider' => 'local', 'code' => 'p1'],
                'installation' => ['installation_id' => self::INSTALL_ID, 'restore_epoch' => self::EPOCH_1],
                'receiver' => [
                    'enabled' => true,
                    'paused' => false,
                    'testMode' => true,
                    'receiverId' => 'receiver-1',
                    'source' => self::SOURCE,
                    'scopeRef' => self::SCOPE_REF,
                    'baseUrl' => 'http://127.0.0.1:18080',
                    'keyId' => self::KEY_ID,
                    'sendSecret' => self::SEND_SECRET,
                    'replySecret' => self::REPLY_SECRET,
                    'timeoutSeconds' => 5,
                    'clockSkewSeconds' => 300,
                ],
            ],
        ]));

        $app->register(EventServiceProvider::class);
        $app->register(FilesystemServiceProvider::class);
        $app->register(DatabaseServiceProvider::class);
        $app->register(CacheServiceProvider::class);
        $app->register(CommerzServiceProvider::class);
        $app->register(CatalogServiceProvider::class);
        $app->register(PricingServiceProvider::class);
        $app->register(InventoryServiceProvider::class);
        $app->register(ShippingServiceProvider::class);
        $app->register(SalesServiceProvider::class);
        $app->register(StoreCoreServiceProvider::class);
        $app->singleton(StoreInstallationProvider::class, static fn (): StoreInstallationProvider => new class implements StoreInstallationProvider
        {
            public function findInstallation(ConnectionInterface $db, ?string $installationId = null, bool $lock = false): ?object
            {
                $q = $db->table('sys_installations')->useWritePdo();
                if ($installationId !== null) {
                    $q->where('installation_id', $installationId);
                }
                if ($lock) {
                    $q->lockForUpdate();
                }
                $row = $q->first(['installation_id', 'restore_epoch']);
                if (! is_object($row) || ! is_string($row->installation_id ?? null) || ! is_string($row->restore_epoch ?? null)) {
                    return null;
                }

                return (object) ['installation_id' => $row->installation_id, 'restore_epoch' => $row->restore_epoch];
            }

            public function findCompletedStep(ExecutionContext $context, string $step): ?object
            {
                $row = DB::connection('pgsql')->table('stp_steps')->useWritePdo()
                    ->where('installation_id', $context->installationId)
                    ->where('site_id', $context->scope->scopeId)
                    ->where('step', $step)
                    ->where('stage', 'done')
                    ->first(['postcondition_digest', 'result_refs']);
                if (! is_object($row) || ! is_string($row->postcondition_digest ?? null) || ! is_string($row->result_refs ?? null)) {
                    return null;
                }

                return (object) [
                    'postcondition_digest' => $row->postcondition_digest,
                    'result_refs' => $row->result_refs,
                ];
            }

            public function findCompletedStepsForSites(ConnectionInterface $db, string $installationId, array $siteIds, string $step, bool $sharedLock = false): array
            {
                if ($siteIds === []) {
                    return [];
                }
                $q = $db->table('stp_steps')->useWritePdo()
                    ->where('installation_id', $installationId)
                    ->whereIn('site_id', $siteIds)
                    ->where('step', $step)
                    ->where('stage', 'done');
                if ($sharedLock) {
                    $q->sharedLock();
                }
                $out = [];
                foreach ($q->get(['site_id', 'postcondition_digest', 'result_refs']) as $row) {
                    if (is_string($row->postcondition_digest ?? null) && is_string($row->result_refs ?? null)) {
                        $out[] = (object) [
                            'site_id' => is_string($row->site_id ?? null) ? $row->site_id : '',
                            'postcondition_digest' => $row->postcondition_digest,
                            'result_refs' => $row->result_refs,
                        ];
                    }
                }

                return $out;
            }
        });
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

        // Run real migrations on pg-app cluster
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
            $root.'/extra/vendors/commerz/packages/core/database/migrations',
            $root.'/extra/vendors/commerz/packages/catalog/database/migrations',
            $root.'/extra/vendors/commerz/packages/pricing/database/migrations',
            $root.'/extra/vendors/commerz/packages/inventory/database/migrations',
            $root.'/extra/vendors/commerz/packages/shipping/database/migrations',
            $root.'/extra/vendors/commerz/packages/sales/database/migrations',
            $root.'/products/store/core/database/migrations',
        ]);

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

        $this->seedInstallationAndCatalog();
    }

    protected function tearDown(): void
    {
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
            channel: 'retail',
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
     * Builds a signed runnable release tree (`vendor/autoload.php`, `artisan`, `composer.lock`,
     * `pnpm-lock.yaml`, `bootstrap/plan.json`, `bootstrap/registry.json`, `bootstrap/schema-plan.json`,
     * `public/build/manifest.json`, and `database/migrations/0001.php`) passing `StagingTree::verifyExistingTree`.
     *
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
            'profile' => 'store',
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
     * Places a real Commerz ConfirmedCheckout order and returns [orderId, eventId].
     *
     * @return array{orderId: string, eventId: string}
     */
    protected function placeOrder(string $idemKey, string $guestToken): array
    {
        $channelId = $this->channelId ?? throw new \LogicException;
        $sellable = $this->sellableRef ?? throw new \LogicException;
        $commerceCtx = CommerceContext::for($channelId, Currency::of('RUB'), 'ru');

        $cart = Sales::carts()->create(new CreateCart($commerceCtx));
        $cart = Sales::carts()->addLine(new AddCartLine($cart->id, $sellable, 1));
        $cart = Sales::carts()->selectDelivery(new SelectDelivery(
            cart: $cart->id,
            methodCode: 'pickup',
            mode: DeliveryMode::LocalPickup,
            pickupPoint: new PickupPointDestination(
                pointId: 'p1',
                provider: 'local',
                mode: DeliveryMode::LocalPickup,
                address: new Address('RU', city: 'Тестград', lines: ['ул. Примерная, д. 1']),
                name: 'Пункт выдачи',
            ),
        ));

        $subjectHash = hash('sha256', $guestToken);
        DB::table('str_cart_access')->insert([
            'installation_id' => self::INSTALL_ID,
            'site_id' => self::SITE_ID,
            'cart_id' => $cart->id->value,
            'subject_hash' => $subjectHash,
            'restore_epoch' => self::EPOCH_1,
            'generation' => 1,
        ]);

        $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id,
            expectedVersion: $cart->version,
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $subjectHash,
            testMode: true,
            ttlSeconds: 900,
            aliases: [(string) $sellable => 'v1'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));

        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            termsHash: $offer->termsHash,
            expectedTotal: Money::ofMinor(self::UNIT_PRICE_MINOR, Currency::of('RUB')),
            idempotencyKey: IdempotencyKey::of($idemKey),
            scopeRef: self::INSTALL_ID.'/'.self::SITE_ID,
            subjectRef: $subjectHash,
            testMode: true,
            aliases: [(string) $sellable => 'v1'],
            sellerRef: 'seller1',
            saleTermsVersion: 'demo-1',
            rulesVersion: 'retail-1',
        ));
        self::assertTrue($receipt->isPlaced());
        $orderId = $receipt->orderId !== null ? $receipt->orderId->value : throw new \LogicException;
        $eventId = $receipt->eventId ?? throw new \LogicException;

        return ['orderId' => $orderId, 'eventId' => $eventId];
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

    protected function bindReceiver(SignedInMemoryReceiver $receiver): OutboxDispatcher
    {
        $this->app()->instance(ExchangeTransport::class, $receiver);
        $this->app()->forgetInstance(SignedExchange::class);
        $this->app()->forgetInstance(OrderPlacedConsumer::class);
        $this->app()->forgetInstance(OutboxDispatcher::class);

        return $this->app()->make(OutboxDispatcher::class);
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

        return StrictJson::decodeObject($raw, 65536, 12);
    }

    protected function makeJpeg(): string
    {
        $img = imagecreatetruecolor(64, 64);
        self::assertNotFalse($img);
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    private function seedInstallationAndCatalog(): void
    {
        $now = '2026-12-30T00:00:00+00:00';
        DB::table('sys_installations')->insert([
            'installation_id' => self::INSTALL_ID,
            'edition' => 'store',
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

        $rub = Currency::of('RUB');
        $ru = static fn (string $t): LocalizedText => LocalizedText::of('ru', $t);
        $store = Commerz::stores()->create(new CreateStore('shop1', 'Магазин', $rub));
        $channel = Commerz::channels()->create(new CreateChannel($store->id, 'retail', 'Розница', [$rub], ['ru'], pricesIncludeTax: true));
        $type = Catalog::productTypes()->create(new CreateProductType('mugs', $ru('Кружки')));
        $product = Catalog::products()->create(new CreateProduct($type->id, 'cup-j10', $ru('Кружка J10')));
        $variant = Catalog::variants()->create(new CreateVariant($product->id, 'J10-MUG', weightGrams: 400));
        Catalog::listings()->publish(new PublishProduct($product->id, $channel->id));
        $priceList = Pricing::priceLists()->create(new CreatePriceList('retail', 'Розница', $rub, [$channel->id]));
        Pricing::prices()->set(new SetPrice($priceList->id, $variant->sellable, Money::ofMinor(self::UNIT_PRICE_MINOR, $rub)));
        Pricing::taxes()->defineClass(new DefineTaxClass('standard', 'Основной'));
        Pricing::taxes()->defineZone(new DefineTaxZone('ru', 'Россия', [new TaxZoneMember('RU')]));
        Pricing::taxes()->setRate(new SetTaxRate('standard', 'ru', 0, 'demo'));
        $zone = Shipping::zones()->create(new CreateZone('ru', 'Россия', [ZoneMember::country('RU')]));
        Shipping::pickupPoints()->upsert(new UpsertPickupPoint('local', 'p1', $ru('ПВЗ'), new Address('RU', city: 'Москва', lines: ['ул. Тест, 1']), DeliveryMode::LocalPickup));
        $rate = new ZoneRate($zone->id, $rub, new RateSpec('flat', ['amount' => Money::zero($rub)]), taxIncluded: true);
        $method = Shipping::methods()->create(new CreateMethod('pickup', $ru('Самовывоз'), 'manual', [$channel->id], [$rate], mode: DeliveryMode::LocalPickup));
        $location = Inventory::locations()->create(new CreateLocation('msk', 'Склад'));
        Inventory::sources()->assign(new AssignSource($channel->id, $location->id, 100));
        $item = Inventory::items()->create(new CreateStockItem($variant->sku));
        Inventory::items()->link(new LinkSellable($variant->sellable, $item->id, 1));
        Inventory::stock()->receive(new ReceiveStock($item->id, $location->id, 10));

        $refs = [
            'channel' => $channel->id->value,
            'testMode' => true,
        ];
        DB::table('stp_steps')->insert([
            'installation_id' => self::INSTALL_ID,
            'operation_id' => (string) Str::uuid7(),
            'step' => 'storefront.v1',
            'site_id' => self::SITE_ID,
            'input_hash' => str_repeat('1', 64),
            'attempt' => 1,
            'stage' => 'done',
            'postcondition_digest' => StrictJson::digest($refs),
            'result_refs' => json_encode($refs, JSON_THROW_ON_ERROR),
            'updated_at' => $now,
        ]);

        $this->channelId = $channel->id;
        $this->sellableRef = $variant->sellable;
        $this->demoRefs = new DemoRefs(
            store: $store->id->value,
            channel: $channel->id->value,
            product: $product->id->value,
            v1: (string) $variant->sellable,
            priceList: $priceList->id->value,
            item: $item->id->value,
            location: $location->id->value,
            method: $method->id->value,
            testMode: true,
        );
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

final class SignedInMemoryReceiver implements ExchangeTransport
{
    public int $postRequests = 0;

    public int $getRequests = 0;

    /** @var array<string, array{eventId: string, orderId: string, receiptId: string, eventSha256: string}> */
    public array $receipts = [];

    public function __construct(
        private readonly string $keyId,
        private readonly string $replySecret,
        private readonly string $source,
    ) {}

    public function seedExternalReceipt(string $eventId, string $orderId, string $eventSha256): string
    {
        $receiptId = (string) Str::uuid7();
        $this->receipts[$eventId] = [
            'eventId' => $eventId,
            'orderId' => $orderId,
            'receiptId' => $receiptId,
            'eventSha256' => $eventSha256,
        ];

        return $receiptId;
    }

    public function send(string $method, string $url, array $headers, string $body, int $timeoutSeconds): array
    {
        $upper = strtoupper($method);
        $parsedPath = parse_url($url, PHP_URL_PATH);
        $path = is_string($parsedPath) ? $parsedPath : '';
        $parts = explode('/', trim($path, '/'));
        $eventId = end($parts);
        $ts = (int) ($headers['X-Timestamp'] ?? time());
        $deliveryId = $headers['X-Delivery-Id'] ?? '';
        $attemptId = $headers['X-Attempt-Id'] ?? '';

        if ($upper === 'POST') {
            $this->postRequests++;
            $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $orderId = is_array($decoded) && is_string($decoded['orderId'] ?? null) ? $decoded['orderId'] : '';
            $eventSha = hash('sha256', $body);
            if (! isset($this->receipts[$eventId])) {
                $this->receipts[$eventId] = [
                    'eventId' => $eventId,
                    'orderId' => $orderId,
                    'receiptId' => (string) Str::uuid7(),
                    'eventSha256' => $eventSha,
                ];
            }
            $rec = $this->receipts[$eventId];
            $replyBody = json_encode([
                'source' => $this->source,
                'eventId' => $rec['eventId'],
                'eventSha256' => $rec['eventSha256'],
                'receiptId' => $rec['receiptId'],
            ], JSON_THROW_ON_ERROR);

            return $this->signedResponse(201, $upper, $path, $ts, $deliveryId, $attemptId, $replyBody);
        }

        $this->getRequests++;
        $rec = $this->receipts[$eventId] ?? null;
        if ($rec === null) {
            $replyBody = json_encode(['source' => $this->source, 'eventId' => $eventId, 'found' => false], JSON_THROW_ON_ERROR);

            return $this->signedResponse(404, $upper, $path, $ts, $deliveryId, $attemptId, $replyBody);
        }

        $replyBody = json_encode([
            'source' => $this->source,
            'eventId' => $rec['eventId'],
            'eventSha256' => $rec['eventSha256'],
            'receiptId' => $rec['receiptId'],
        ], JSON_THROW_ON_ERROR);

        return $this->signedResponse(200, $upper, $path, $ts, $deliveryId, $attemptId, $replyBody);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function signedResponse(int $status, string $method, string $path, int $ts, string $deliveryId, string $attemptId, string $body): array
    {
        $sig = SignedExchange::sign(
            SignedExchange::signingString($this->keyId, $method, $path, (string) $status, $ts, $deliveryId, $attemptId, hash('sha256', $body)),
            $this->replySecret,
        );

        return [
            'status' => $status,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Key-Id' => $this->keyId,
                'X-Timestamp' => (string) $ts,
                'X-Delivery-Id' => $deliveryId,
                'X-Attempt-Id' => $attemptId,
                'X-Signature' => $sig,
            ],
            'body' => $body,
        ];
    }
}
