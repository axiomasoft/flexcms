<?php

declare(strict_types=1);

namespace Tests\Feature\Migrate;

use Commerz\Catalog\CatalogServiceProvider;
use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\ListProducts;
use Commerz\CommerzServiceProvider;
use Commerz\Context\CommerceContext;
use Commerz\Facades\Commerz;
use Commerz\Inventory\Facades\Inventory;
use Commerz\Inventory\InventoryServiceProvider;
use Commerz\Inventory\Locations\Data\CreateLocation;
use Commerz\Inventory\Sources\Data\AssignSource;
use Commerz\Inventory\Stock\Data\ListStockLevels;
use Commerz\Money\Currency;
use Commerz\Ports\Prices\Data\ResolvePrice;
use Commerz\Pricing\Facades\Pricing;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Blueprints\BlueprintRepository;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Editing\SaveDraft;
use FlexCMS\Content\Editing\SealRevision;
use FlexCMS\Dam\Dam\SqlAssetManager;
use FlexCMS\Dam\Processing\GdDriver;
use FlexCMS\Dam\Security\SvgSanitizer;
use FlexCMS\Dam\Security\UploadSecurityInspector;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Enums\PrincipalType;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Migrate\Importers\BitrixImporter;
use FlexCMS\Migrate\Importers\CommerceMl1cImporter;
use FlexCMS\Migrate\Importers\WordPressWxrImporter;
use FlexCMS\Migrate\Persistence\MigrationJobRepository;
use FlexCMS\Publication\Redirects\RedirectRepository;
use FlexStore\CmsBridge\Migrate\CommerzCatalogProductSink;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\Connection;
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
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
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
 * Verifies resumable mig_jobs / mig_cursors semantics across all 3 external importers:
 * - WordPressWxrImporter interrupted at 50% and resumed -> 0 duplicates;
 * - BitrixImporter interrupted at 50% and resumed -> 0 duplicates;
 * - CommerceMl1cImporter writes via Commerz public APIs, interrupted & resumed -> 0 duplicates & exact stock.
 */
final class ImporterResumeTest extends TestCase
{
    private const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    private const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    private const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    public const string ACTOR_ID = '01950000-0000-7000-8000-000000000099';

    private string $schema = '';

    private string $tmpDir = '';

    private ?Application $app = null;

    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schema = 'p11_imp_'.bin2hex(random_bytes(4));
        $this->tmpDir = sys_get_temp_dir().'/flexcms_p11_imp_'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir.'/storage', 0700, true);

        $root = dirname(__DIR__, 3);
        $app = new Application($root);
        $this->app = $app;
        $pg = TestEnvironment::pgConnectionConfig('app');
        $pg['search_path'] = $this->schema;

        $app->singleton('config', fn (): Repository => new Repository([
            'app' => ['env' => 'testing', 'locale' => 'ru', 'key' => 'base64:'.base64_encode(str_repeat('m', 32))],
            'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => $pg], 'migrations' => 'migrations'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]]],
            'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $this->tmpDir.'/storage', 'throw' => false]]],
            'vaulter' => ['database' => ['connection' => 'pgsql', 'prefix' => 'v_']],
            'vaulter-media' => ['disk' => 'local', 'dedup' => ['scope' => 'tenant'], 'gc' => ['grace_hours' => 0, 'orphan_grace_hours' => 0]],
            'commerz' => ['connection' => 'pgsql', 'table_prefix' => 'cmz_', 'stock' => 'inventory'],
        ]));

        $app->register(EventServiceProvider::class);
        $app->register(FilesystemServiceProvider::class);
        $app->register(DatabaseServiceProvider::class);
        $app->register(CacheServiceProvider::class);
        $app->register(CommerzServiceProvider::class);
        $app->register(CatalogServiceProvider::class);
        $app->register(PricingServiceProvider::class);
        $app->register(InventoryServiceProvider::class);
        $app->singleton(Factory::class, static fn (Application $a): FilesystemManager => $a->make('filesystem'));

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->boot();

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA public');
        DB::statement("CREATE SCHEMA {$this->schema}");
        DB::statement("SET search_path TO {$this->schema}, public");

        $migrator = new Migrator(
            new DatabaseMigrationRepository($app->make('db'), 'migrations'),
            $app->make('db'),
            new Filesystem,
            $app->make('events'),
        );
        $migrator->getRepository()->createRepository();
        $migrator->run([
            $root.'/extra/vendors/commerz/packages/core/database/migrations',
            $root.'/extra/vendors/commerz/packages/catalog/database/migrations',
            $root.'/extra/vendors/commerz/packages/pricing/database/migrations',
            $root.'/extra/vendors/commerz/packages/inventory/database/migrations',
            $root.'/extra/vendors/vaulter/packages/media/database/migrations',
            $root.'/core/dam/database/migrations/tenant',
            $root.'/packages/content/database/migrations/tenant',
            $root.'/packages/publication/database/migrations/tenant',
            $root.'/packages/migrate/database/migrations',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->app instanceof Application && $this->schema !== '') {
            try {
                DB::statement('SET search_path TO public');
                DB::statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
        }
        $this->removeDir($this->tmpDir);
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_wordpress_wxr_importer_resumes_after_50_percent_interruption_with_zero_duplicates(): void
    {
        $conn = DB::connection('pgsql');
        self::assertInstanceOf(Connection::class, $conn);
        $ctx = $this->ctx();
        $actor = $this->actor();
        $jobs = new MigrationJobRepository($conn);
        $importer = new WordPressWxrImporter(
            $jobs,
            new DocumentManager($conn),
            new SaveDraft($conn),
            new SealRevision($conn),
            $this->buildAssetManager($this->app ?? throw new \LogicException, $conn),
            new RedirectRepository($conn),
        );

        $wxr = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"
     xmlns:content="http://purl.org/rss/1.0/modules/content/"
     xmlns:wp="http://wordpress.org/export/1.2/">
  <channel>
    <title>WP Demo</title>
    <item>
      <title>Post 1</title>
      <link>https://old-wp.test/2025/01/post-one/</link>
      <content:encoded><![CDATA[<p>Body 1</p>]]></content:encoded>
      <category domain="category" nicename="news"><![CDATA[News]]></category>
      <wp:post_id>101</wp:post_id>
      <wp:post_name>post-one</wp:post_name>
      <wp:status>publish</wp:status>
      <wp:post_type>post</wp:post_type>
    </item>
    <item>
      <title>Post 2</title>
      <link>https://old-wp.test/2025/02/post-two/</link>
      <content:encoded><![CDATA[<p>Body 2</p>]]></content:encoded>
      <category domain="category" nicename="news"><![CDATA[News]]></category>
      <wp:post_id>102</wp:post_id>
      <wp:post_name>post-two</wp:post_name>
      <wp:status>publish</wp:status>
      <wp:post_type>post</wp:post_type>
    </item>
    <item>
      <title>Post 3</title>
      <link>https://old-wp.test/2025/03/post-three/</link>
      <content:encoded><![CDATA[<p>Body 3</p>]]></content:encoded>
      <wp:post_id>103</wp:post_id>
      <wp:post_name>post-three</wp:post_name>
      <wp:status>publish</wp:status>
      <wp:post_type>post</wp:post_type>
    </item>
    <item>
      <title>Post 4</title>
      <link>https://old-wp.test/2025/04/post-four/</link>
      <content:encoded><![CDATA[<p>Body 4</p>]]></content:encoded>
      <wp:post_id>104</wp:post_id>
      <wp:post_name>post-four</wp:post_name>
      <wp:status>publish</wp:status>
      <wp:post_type>post</wp:post_type>
    </item>
  </channel>
</rss>
XML;

        // First attempt fails at 50% (after 2 of 4 posts)
        try {
            $importer->import($ctx, $actor, $wxr, onStep: static function (string $kind, string $extId, int $n): void {
                if ($n === 2) {
                    throw new RuntimeException('simulated_50_percent_crash');
                }
            });
            self::fail('Expected simulated crash at 50%.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_50_percent_crash', $e->getMessage());
        }

        $failedJob = $conn->table('mig_jobs')->where('source_kind', 'wordpress_wxr')->first();
        self::assertNotNull($failedJob);
        self::assertSame('failed', $failedJob->status);
        $failedJobId = $failedJob->id;
        self::assertIsString($failedJobId);
        $jobId = $failedJobId;
        self::assertSame(2, $conn->table('cms_documents')->count());

        // Resume same jobId -> imports remaining 2 posts, 0 duplicates
        $report = $importer->import($ctx, $actor, $wxr, jobId: $jobId);
        self::assertTrue($report->resumed);
        self::assertSame(2, $report->counts['posts']);
        self::assertSame(2, $report->skippedByCursor);
        self::assertSame(4, $conn->table('cms_documents')->count());
        self::assertSame(4, $conn->table('pub_redirects')->count());
        self::assertSame('completed', $jobs->findJob($jobId)?->status);

        // Third run is a complete no-op
        $replay = $importer->import($ctx, $actor, $wxr, jobId: $jobId);
        self::assertSame(0, $replay->counts['posts']);
        self::assertSame(4, $replay->skippedByCursor);
        self::assertSame(4, $conn->table('cms_documents')->count());
    }

    public function test_bitrix_importer_resumes_after_50_percent_interruption_with_zero_duplicates(): void
    {
        $conn = DB::connection('pgsql');
        $ctx = $this->ctx();
        $actor = $this->actor();
        $jobs = new MigrationJobRepository($conn);
        $blueprints = new BlueprintRepository($conn);
        $importer = new BitrixImporter($jobs, $blueprints, new CompileType, new DocumentManager($conn), new SaveDraft($conn), new SealRevision($conn));

        $payload = [
            'iblocks' => [
                [
                    'code' => 'news_articles',
                    'name' => 'News',
                    'properties' => [
                        ['code' => 'subtitle', 'name' => 'Subtitle', 'type' => 'S', 'max' => 200],
                        ['code' => 'read_time', 'name' => 'Read time', 'type' => 'N'],
                    ],
                ],
            ],
            'sections' => [
                ['xmlId' => 'sec-1', 'iblockCode' => 'news_articles', 'code' => 'company', 'name' => 'Company'],
            ],
            'elements' => [
                ['xmlId' => 'el-1', 'iblockCode' => 'news_articles', 'sectionXmlId' => 'sec-1', 'code' => 'launch', 'name' => 'Launch', 'detailText' => 'Hello'],
                ['xmlId' => 'el-2', 'iblockCode' => 'news_articles', 'sectionXmlId' => 'sec-1', 'code' => 'update', 'name' => 'Update', 'detailText' => 'World'],
            ],
        ];

        try {
            $importer->import($ctx, $actor, $payload, onStep: static function (string $kind, string $extId, int $n): void {
                if ($n === 2) {
                    throw new RuntimeException('bitrix_crash');
                }
            });
            self::fail('Expected bitrix crash.');
        } catch (RuntimeException) {
        }

        $jobId = (string) $conn->table('mig_jobs')->where('source_kind', 'bitrix')->value('id');
        $report = $importer->import($ctx, $actor, $payload, jobId: $jobId);
        self::assertTrue($report->resumed);
        self::assertSame(2, $report->counts['elements']);
        self::assertNotNull($blueprints->find($ctx, 'news_articles'));
        self::assertSame(3, $conn->table('cms_documents')->count()); // 1 section + 2 elements
    }

    public function test_commerceml_1c_importer_writes_via_commerz_apis_and_resumes_with_zero_duplicates(): void
    {
        $conn = DB::connection('pgsql');
        $ctx = $this->ctx();
        $actor = $this->actor();
        $rub = Currency::of('RUB');

        $store = Commerz::stores()->create(new CreateStore('cml-shop', '1C Shop', $rub));
        $channel = Commerz::channels()->create(new CreateChannel($store->id, 'retail', 'Retail', [$rub], ['ru'], pricesIncludeTax: true));
        $priceList = Pricing::priceLists()->create(new CreatePriceList('retail', 'Retail', $rub, [$channel->id]));
        $location = Inventory::locations()->create(new CreateLocation('wh-1', 'Main Warehouse'));
        Inventory::sources()->assign(new AssignSource($channel->id, $location->id, 100));

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<КоммерческаяИнформация ВерсияСхемы="2.07">
  <Классификатор>
    <Группы>
      <Группа>
        <Ид>grp-dishes</Ид>
        <Наименование>Посуда</Наименование>
      </Группа>
    </Группы>
  </Классификатор>
  <Каталог>
    <Товары>
      <Товар>
        <Ид>prod-mug</Ид>
        <Артикул>MUG-1C</Артикул>
        <Наименование>Кружка 1С</Наименование>
        <Группы><Ид>grp-dishes</Ид></Группы>
      </Товар>
      <Товар>
        <Ид>prod-plate</Ид>
        <Артикул>PLATE-1C</Артикул>
        <Наименование>Тарелка 1С</Наименование>
        <Группы><Ид>grp-dishes</Ид></Группы>
      </Товар>
    </Товары>
  </Каталог>
  <ПакетПредложений>
    <Предложения>
      <Предложение>
        <Ид>prod-mug#v1</Ид>
        <Артикул>MUG-1C-01</Артикул>
        <Цены><Цена><ЦенаЗаЕдиницу>499.50</ЦенаЗаЕдиницу></Цена></Цены>
        <Количество>15</Количество>
      </Предложение>
      <Предложение>
        <Ид>prod-plate#v1</Ид>
        <Артикул>PLATE-1C-01</Артикул>
        <Цены><Цена><ЦенаЗаЕдиницу>890.00</ЦенаЗаЕдиницу></Цена></Цены>
        <Количество>7</Количество>
      </Предложение>
    </Предложения>
  </ПакетПредложений>
</КоммерческаяИнформация>
XML;

        $importer = new CommerceMl1cImporter(new MigrationJobRepository($conn), new CommerzCatalogProductSink);

        try {
            $importer->import($ctx, $actor, $xml, $channel->id->value, $priceList->id->value, $location->id->value, $rub->code, onStep: static function (string $kind, string $extId, int $n): void {
                if ($n === 3) {
                    throw new RuntimeException('cml_crash');
                }
            });
            self::fail('Expected CommerceML crash.');
        } catch (RuntimeException) {
        }

        $jobId = (string) $conn->table('mig_jobs')->where('source_kind', 'commerceml_1c')->value('id');
        $report = $importer->import($ctx, $actor, $xml, $channel->id->value, $priceList->id->value, $location->id->value, $rub->code, jobId: $jobId);
        self::assertTrue($report->resumed);
        self::assertSame(2, $report->counts['offers']);
        self::assertSame(2, $report->counts['prices']);
        self::assertSame(2, $report->counts['stock']);

        // Replay must NOT double-receive stock or duplicate products
        $replay = $importer->import($ctx, $actor, $xml, $channel->id->value, $priceList->id->value, $location->id->value, $rub->code, jobId: $jobId);
        self::assertSame(0, $replay->counts['products']);
        self::assertSame(0, $replay->counts['stock']);

        $products = Catalog::products()->list(new ListProducts(first: 20))->items;
        self::assertCount(2, $products);

        $commerceCtx = CommerceContext::for($channel->id, $rub, 'ru');
        $variant = Catalog::variants()->findBySku('MUG-1C-01');
        $resolvedPrice = Pricing::prices()->resolveMany([new ResolvePrice($variant->sellable, 1)], $commerceCtx)[0];
        self::assertSame(49950, $resolvedPrice->unit->amountMinor);

        $levels = Inventory::stock()->list(new ListStockLevels(location: $location->id, first: 20))->items;
        $onHandBySku = [];
        foreach ($levels as $lvl) {
            $item = Inventory::items()->find($lvl->item);
            $onHandBySku[$item->sku] = $lvl->onHand;
        }
        self::assertSame(['MUG-1C-01' => 15, 'PLATE-1C-01' => 7], $onHandBySku);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    private function actor(): Principal
    {
        return new class implements Principal
        {
            public function principalId(): string
            {
                return ImporterResumeTest::ACTOR_ID;
            }

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }

            public function authVersion(): int
            {
                return 1;
            }
        };
    }

    private function buildAssetManager(Application $app, Connection $conn): SqlAssetManager
    {
        $dbOptions = new DatabaseOptions(connection: 'pgsql', tablePrefix: 'v_');
        $app->instance(DatabaseOptions::class, $dbOptions);
        $app->instance(WriteScope::class, new WriteScope($dbOptions));
        $vaulterDb = new VaulterDatabase($dbOptions, $app->make('db'), $app);
        $app->instance(VaulterDatabase::class, $vaulterDb);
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
        $app->instance(MetricsRecorder::class, $metrics);
        $storageDriver = new FlysystemStorageDriver($mediaOptions);
        $contentStore = new Sha256ContentStore($storageDriver, static fn (): null => null);
        $blobLock = new BlobLock($vaulterDb);
        $blobRepo = new BlobStoreRepository($mediaOptions, $blobLock, $vaulterDb);
        $idStrategy = new IdStrategyResolver(IdsOptions::fromArray([]));
        $pinStore = new BlobPinStore($vaulterDb, $blobLock, $blobRepo, $contentStore, $dbOptions, $idStrategy, $mediaOptions);
        $blobStore = new BlobStore($contentStore, $blobLock, $blobRepo, $vaulterDb, $mediaOptions, static fn (): null => null);
        $clock = new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-30T00:00:00Z', new DateTimeZone('UTC'));
            }
        };

        return new SqlAssetManager($conn, $vaulterDb, $blobStore, $pinStore, new UploadSecurityInspector, new SvgSanitizer, new GdDriver, $clock);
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
