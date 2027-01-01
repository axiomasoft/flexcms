<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use Flex\Dam\Processing\GdDriver;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Data\PageRequest;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\AssertsQueryBudget;
use Tests\Support\TestEnvironment;

final class QueryBudgetTest extends TestCase
{
    use AssertsQueryBudget;

    private string $schemaName = '';

    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'perf_budget_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $config = TestEnvironment::pgConnectionConfig('app');
        $capsule->addConnection($config);
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");
        DB::statement('CREATE TABLE perf_orders (id INTEGER PRIMARY KEY, account_id TEXT NOT NULL, label TEXT NOT NULL)');
        DB::statement('CREATE TABLE perf_items (id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL, sku TEXT NOT NULL)');

        for ($i = 1; $i <= 50; $i++) {
            DB::table('perf_orders')->insert(['id' => $i, 'account_id' => 'acc-1', 'label' => "Order {$i}"]);
            DB::table('perf_items')->insert(['id' => $i * 10 + 1, 'order_id' => $i, 'sku' => "SKU-{$i}-A"]);
            DB::table('perf_items')->insert(['id' => $i * 10 + 2, 'order_id' => $i, 'sku' => "SKU-{$i}-B"]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->schemaName !== '') {
            DB::statement('SET search_path TO public');
            DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
        }
        DB::disconnect();
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_batched_order_item_loading_scales_in_constant_sql_queries(): void
    {
        $loadBatched = static function (int $limit): int {
            $orders = DB::table('perf_orders')->where('account_id', 'acc-1')->orderBy('id')->limit($limit)->get();
            $ids = [];
            foreach ($orders as $order) {
                if (is_int($order->id)) {
                    $ids[] = $order->id;
                }
            }
            $items = DB::table('perf_items')->whereIn('order_id', $ids)->orderBy('id')->get();

            return count($items);
        };

        $this->assertConstantQueryCount(
            small: static fn (): int => $loadBatched(5),
            large: static fn (): int => $loadBatched(50),
            maxDelta: 0,
            message: 'Batched loading must execute identical O(1) SQL queries for 5 and 50 rows.',
        );

        $count = $this->assertQueryCountAtMost(2, static fn (): int => $loadBatched(50));
        self::assertSame(100, $count);

        $this->assertZeroDuplicateQueries(static fn (): int => $loadBatched(50));
    }

    public function test_warm_page_cache_hit_executes_zero_sql_queries_and_zero_gd_decodes(): void
    {
        $cache = new LaravelPageCache(new Repository(new ArrayStore), ttlSeconds: 600);
        $scope = new ExecutionContext(
            installationId: 'inst-1',
            tenantId: 'acc-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $key = PageRequest::buildKey($scope, 1, '/catalog', 'ru');
        $cache->put($key, ['html' => '<main>Cached</main>', 'etag' => 'W/"v1"']);

        $beforeGd = GdDriver::$decodeCount;
        $hit = $this->assertQueryCountAtMost(0, static fn (): ?array => $cache->get($key));

        self::assertSame(['html' => '<main>Cached</main>', 'etag' => 'W/"v1"'], $hit);
        self::assertSame($beforeGd, GdDriver::$decodeCount);
    }
}
