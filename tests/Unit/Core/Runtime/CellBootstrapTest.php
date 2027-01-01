<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Config\Laravel\ConfigRegistrar;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Bootstrap\AppBootstrap;
use Flex\Runtime\Bootstrap\AppBootstrapConfig;
use Flex\Runtime\Data\CellDatabaseOptions;
use Flex\Runtime\Data\CellManifest;
use Flex\Runtime\Data\PostgresEndpoint;
use Flex\Runtime\Database\DatabaseConfigFactory;
use Flex\Runtime\TenantQueueRegistrar;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use InvalidArgumentException;
use LogicException;
use Packman\Config\Exceptions\InvalidConfiguration;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CellBootstrapTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    public function test_typed_routes_and_manifest_are_applied_before_runtime_compilation(): void
    {
        $base = sys_get_temp_dir().'/flex-cell-'.bin2hex(random_bytes(8));
        mkdir($base.'/config', 0700, true);
        try {
            file_put_contents($base.'/service.json', json_encode([
                'id' => 'orders',
                'db' => ['schemas' => ['orders'], 'roles' => ['runtime' => 'orders_runtime']],
                'processes' => ['worker' => ['queues' => ['invoices', 'delivery']]],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($base.'/config/database.php', "<?php return ['default' => 'pgsql', 'connections' => []];");
            $options = new CellDatabaseOptions(
                tenant: new PostgresEndpoint('pool', 6432, 'account', 'orders_runtime', '  secret  '),
                control: new PostgresEndpoint('pool', 6432, 'control', 'orders_control', 'secret'),
                central: new PostgresEndpoint('registry', 5432, 'root', 'root_runtime', 'secret'),
            );
            $app = AppBootstrap::create(new AppBootstrapConfig(
                basePath: $base,
                appId: 'orders',
                topology: RuntimeTopology::ModularBox,
                database: $options,
            ));
            $app->bootstrapWith([LoadConfiguration::class]);
            ConfigRegistrar::registerHost($app);

            $runtime = $app->make(RuntimeOptions::class);
            self::assertSame('orders', $runtime->serviceId);
            self::assertSame(['orders:invoices', 'orders:delivery'], $runtime->queueNames);
            self::assertSame('orders_runtime', $app->make(CellManifest::class)->runtimeRole);
            $repository = $app->make(Repository::class);
            self::assertSame('orders:invoices', $repository->string('queue.connections.database.queue'));
            self::assertSame('root', $repository->string('database.connections.central.database'));
            self::assertSame('control', $repository->string('database.connections.control.database'));
            self::assertSame('account', $repository->string('database.connections.pgsql.database'));
            self::assertSame('orders,ext,pg_temp', $repository->string('database.connections.tenant.search_path'));
            self::assertSame('  secret  ', $repository->string('database.connections.pgsql.password'));
            self::assertSame('verify-full', $repository->string('database.connections.pgsql.sslmode'));
            self::assertFalse($repository->has('database.connections.pgsql_direct'));
            $pdo = $repository->array('database.connections.pgsql.options');
            self::assertFalse($pdo[PDO::ATTR_PERSISTENT]);
            self::assertFalse($pdo[PDO::ATTR_EMULATE_PREPARES]);
            self::assertTrue($pdo[Pgsql::ATTR_DISABLE_PREPARES]);
        } finally {
            (new Filesystem)->deleteDirectory($base);
        }
    }

    public function test_runtime_rejects_unknown_role_targets_and_undeclared_control_nodes(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $app->instance('config', new Repository(['runtime' => [
            'cells' => ['orders'],
            'control_plane_cell' => 'unknown',
            'role_to_cell_map' => ['worker' => 'other'],
        ]]));
        ConfigRegistrar::registerHost($app);
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessageMatches('/(?=.*runtime\.control_plane_cell)(?=.*runtime\.role_to_cell_map)/s');
        $app->make(RuntimeOptions::class);
    }

    public function test_distributed_cell_rejects_disabled_http_boundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppBootstrapConfig(
            basePath: dirname(__DIR__, 4),
            appId: 'orders',
            topology: RuntimeTopology::Distributed,
            enableContextRequestBoundary: false,
        );
    }

    public function test_provisioned_connections_reject_persistent_handles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DatabaseConfigFactory::pdoOptions([PDO::ATTR_PERSISTENT => true]);
    }

    public function test_migration_endpoint_cannot_target_another_account(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CellDatabaseOptions(
            tenant: new PostgresEndpoint('pool', 6432, 'account', 'orders_runtime', 'secret'),
            control: new PostgresEndpoint('pool', 6432, 'control', 'orders_control', 'secret'),
            direct: new PostgresEndpoint('db', 5432, 'other', 'orders_migrator', 'secret'),
        );
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function unsafeQueues(): iterable
    {
        yield 'queued inside transaction' => ['queue.connections.database.after_commit', true];
        yield 'sync after commit' => ['queue.connections.sync.after_commit', true];
        yield 'failed jobs on account' => ['queue.failed.database', 'pgsql'];
        yield 'in-memory store' => ['cache.stores.central.driver', 'array'];
        yield 'wrong driver in URL' => ['database.connections.central.url', 'mysql://operator@registry/root'];
        yield 'missing login' => ['database.connections.central.username', null];
        yield 'wrong central driver' => ['database.connections.central.driver', 'sqlite'];
        yield 'multiple stores' => ['tenant.central_cache_stores', ['central', 'other']];
        yield 'unknown store' => ['tenant.central_cache_stores', ['absent']];
        yield 'cache on account' => ['cache.stores.central.connection', 'pgsql'];
        yield 'locks on account' => ['cache.stores.central.lock_connection', 'pgsql'];
    }

    #[DataProvider('unsafeQueues')]
    public function test_distributed_boot_rejects_unsafe_queue_settings(string $key, mixed $value): void
    {
        $config = new Repository;
        $config->set([
            'queue.connections.database.after_commit' => false,
            'queue.connections.sync.after_commit' => false,
            'queue.failed.database' => 'central',
            'database.connections.central.driver' => 'pgsql',
            'database.connections.central.username' => 'registry_runtime',
            'database.connections.central.database' => 'accounts',
            'tenant.central_cache_stores' => ['central'],
            'cache.stores.central' => ['driver' => 'database', 'connection' => 'central'],
        ]);
        TenantQueueRegistrar::assertBootInvariants($config);

        $config->set($key, $value);
        $this->expectException(LogicException::class);
        TenantQueueRegistrar::assertBootInvariants($config);
    }
}
