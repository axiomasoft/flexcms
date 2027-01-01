<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Site\Exceptions\MisdirectedHostException;
use Flex\Site\Http\ResolveSite;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class AppSiteBackfillAndRoutingTest extends TestCase
{
    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p05_appsite_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('default');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");

        $rtMig = require dirname(__DIR__, 3).'/core/runtime/database/migrations/2026_12_30_000100_create_rt_apps_tables.php';
        self::assertIsObject($rtMig);
        self::assertTrue(method_exists($rtMig, 'up'));
        $rtMig->up();

        $siteMig = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php';
        self::assertIsObject($siteMig);
        self::assertTrue(method_exists($siteMig, 'up'));
        $siteMig->up();

        $this->capsule = $capsule;
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            $conn = $this->capsule->getConnection('default');
            $conn->statement('RESET search_path');
            $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            $conn->disconnect();
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_rt_apps_wire_prefix_collision_rejected_and_site_backfill_and_host_app_site_421(): void
    {
        $capsule = $this->capsule;
        self::assertInstanceOf(Capsule::class, $capsule);
        $conn = $capsule->getConnection('default');

        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $otherAppId = '01950000-0000-7000-8000-000000000099';
        $now = '2026-12-30T00:00:00+00:00';

        // Insert a legacy site row BEFORE backfill migration.
        $conn->table('site_sites')->insert([
            'installation_id' => $installId,
            'site_id' => $siteId,
            'account_id' => 'acc-1',
            'handle' => 'main',
            'title' => 'Main Site',
            'default_locale' => 'ru',
            'enabled_locales' => json_encode(['ru'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $conn->table('site_bindings')->insert([
            'installation_id' => $installId,
            'binding_id' => '01950000-0000-7000-8000-000000000200',
            'site_id' => $siteId,
            'host' => 'site.example',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => $now,
        ]);

        $backfill = require dirname(__DIR__, 3).'/packages/site/database/migrations/2026_12_30_000200_add_app_id_to_site_sites.php';
        self::assertIsObject($backfill);
        self::assertTrue(method_exists($backfill, 'up'));
        $backfill->up();

        $expectedAppId = ExecutionContext::defaultAppIdForInstallation($installId);
        $backfilledSite = $conn->table('site_sites')->where('site_id', $siteId)->first();
        self::assertNotNull($backfilledSite);
        self::assertSame($expectedAppId, $backfilledSite->app_id);

        $rtApp = $conn->table('rt_apps')->where('app_id', $expectedAppId)->first();
        self::assertNotNull($rtApp);
        self::assertSame('site', $rtApp->slug);
        self::assertSame('site', $rtApp->wire_prefix);

        // rt_apps rejects slug violating DNS/wire-safe CHECK (e.g., underscore).
        try {
            $conn->statement(
                "INSERT INTO rt_apps (installation_id, app_id, slug, title, isolation_mode) VALUES (?, ?, 'a_b', 'Bad', 'single')",
                [$installId, '01950000-0000-7000-8000-000000000088'],
            );
            self::fail('Expected CHECK violation for underscore slug.');
        } catch (QueryException) {
            // Expected.
        }

        // Host -> App -> Site -> 421 Misdirected Request.
        $infoSchemaQueries = 0;
        $conn->listen(static function (QueryExecuted $query) use (&$infoSchemaQueries): void {
            if (str_contains(strtolower($query->sql), 'information_schema.columns')) {
                $infoSchemaQueries++;
            }
        });

        $resolver = new ResolveSite($capsule->getDatabaseManager());
        $match = $resolver->resolve($installId, 'site.example', '/', $expectedAppId);
        self::assertSame($siteId, $match->siteId);
        self::assertSame($expectedAppId, $match->appId);

        $matchSecond = $resolver->resolve($installId, 'site.example', '/', $expectedAppId);
        self::assertSame($siteId, $matchSecond->siteId);
        self::assertSame(0, $infoSchemaQueries, 'Routing must not inspect the schema.');

        $this->expectException(MisdirectedHostException::class);
        $resolver->resolve($installId, 'site.example', '/', $otherAppId);
    }
}
