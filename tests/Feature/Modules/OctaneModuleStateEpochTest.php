<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Flex\Foundation\Modules\Lifecycle\PackmanModuleStateStore;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Foundation\Modules\ModuleCompositionPolicy;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Packman\Modules\Internal\Lifecycle\DatabaseModuleStateReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestEnvironment;

final class OctaneModuleStateEpochTest extends TestCase
{
    private string $schemaName = '';

    private ?Capsule $capsule = null;

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->schemaName = 't05_mod_epoch_'.bin2hex(random_bytes(4));

        $app = new Application($root);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('pgsql')->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");

        $migrations = glob($root.'/extra/vendors/packman/packages/modules/database/migrations/tenant/*.php');
        self::assertIsArray($migrations);
        sort($migrations, SORT_STRING);
        foreach ($migrations as $file) {
            /** @var object $migration */
            $migration = require $file;
            if (method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        $this->capsule = $capsule;
        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_middleware_immediately_reflects_packman_lifecycle_epoch_changes_on_real_schema(): void
    {
        $root = dirname(__DIR__, 3);
        $conn = $this->connection;
        $capsule = $this->capsule;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(Capsule::class, $capsule);

        $reader = new DatabaseModuleStateReader(
            connections: $capsule->getDatabaseManager(),
            connection: 'pgsql',
        );
        $composition = new ModuleCompositionPolicy(
            compiledStore: new CompiledRegistryStore($root.'/bootstrap/cache/flex-modules.php'),
            discoverer: new ModuleDiscoverer(new ModuleInventory($root.'/vendor/composer/installed.json', $root)),
        );
        $store = new PackmanModuleStateStore($reader, $composition);
        $middleware = new EnsureModuleActive($store);
        $next = static fn (Request $request): Response => new Response('ok', Response::HTTP_OK);

        $extension = 'flexcms/block-declarative';
        $moduleId = (string) Str::uuid7();
        $now = gmdate('Y-m-d H:i:sP');

        // Composition module is always enabled with zero rows in mod_modules.
        self::assertSame(0, DB::table('mod_modules')->count());
        self::assertSame(
            Response::HTTP_OK,
            $middleware->handle(Request::create('/forms'), $next, 'flexcms/forms')->getStatusCode(),
        );

        // Extension starts disabled (no row in mod_modules).
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $middleware->handle(Request::create('/ext'), $next, $extension)->getStatusCode(),
        );

        $enabled = false;
        $expectedEpoch = 0;

        for ($i = 1; $i <= 50; $i++) {
            if ($i % 10 === 0) {
                $enabled = ! $enabled;
                $expectedEpoch++;
                $from = $enabled ? 'disabled' : 'enabled';
                $to = $enabled ? 'enabled' : 'disabled';
                if ($expectedEpoch === 1) {
                    $conn->table('mod_modules')->insert([
                        'id' => $moduleId,
                        'name' => $extension,
                        'state' => $to,
                        'edition' => 'standard',
                        'version' => '1.0.0',
                        'enabled_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $conn->table('mod_modules')->where('name', $extension)->update([
                        'state' => $to,
                        'updated_at' => $now,
                    ]);
                }
                $conn->table('mod_lifecycle_log')->insert([
                    'id' => (string) Str::uuid7(),
                    'module_name' => $extension,
                    'operation' => $enabled ? 'enable' : 'disable',
                    'from_state' => $from,
                    'to_state' => $to,
                    'status' => 'success',
                    'actor_type' => 'system',
                    'actor_id' => 'test',
                    'details' => '{}',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $response = $middleware->handle(Request::create('/ext'), $next, $extension);
            self::assertSame($expectedEpoch, $middleware->cachedEpoch(), "Worker epoch drifted at request #{$i}.");
            self::assertSame(
                $enabled ? Response::HTTP_OK : Response::HTTP_NOT_FOUND,
                $response->getStatusCode(),
                "Stale extension module state observed at request #{$i}.",
            );

            // Composition module remains enabled throughout.
            self::assertSame(
                Response::HTTP_OK,
                $middleware->handle(Request::create('/forms'), $next, 'flexcms/forms')->getStatusCode(),
            );
        }
    }
}
