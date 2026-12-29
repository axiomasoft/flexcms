<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Schema\Testing\SchemaTesting;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use LogicException;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Testkit\PackageTestCase as BasePackageTestCase;

use function Orchestra\Testbench\load_migration_paths;

#[Spi(kind: SpiKind::Call, since: '1.0')]
abstract class PackageTestCase extends BasePackageTestCase
{
    /** Fingerprint of the schema this process migrated for RefreshDatabase suites. */
    private static ?string $migratedSchema = null;

    /**
     * The test migrated (or reused) the per-process schema on SQLite in memory. Testbench forgets that database after
     * every test, so each RefreshDatabase test would rebuild the whole schema; keeping the connection gives SQLite the
     * same build-once, transaction-per-test cycle as the server engines.
     */
    private bool $keepsInMemorySchema = false;

    protected function application(): Application
    {
        if ($this->app === null) {
            throw new LogicException('The test application has not been initialized.');
        }

        return $this->app;
    }

    /** @return list<class-string> */
    abstract protected function chatomProviders(): array;

    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return $this->chatomProviders();
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->databaseConnection());
    }

    public static function supportFile(string $file): string
    {
        return __DIR__.'/'.$file;
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->wipeGuardedDatabase();
        $directory = sys_get_temp_dir().'/chatom-package-schema-'.getmypid();
        SchemaTesting::syncMigrationFiles($directory);

        if (is_dir($directory)) {
            $this->application()->make(Migrator::class)->path($directory);
        }

        // Nothing is generated when the migrations are already files of the providers' own directories, yet the
        // migration set still differs from one module's application to the next: the check runs either way.
        if (static::usesRefreshDatabaseTestingConcern()) {
            $this->migrateOncePerProcess($directory);

            return;
        }

        if (is_dir($directory)) {
            // Testbench immediately migrates these paths for suites without RefreshDatabase.
            // Include provider migrations so external default-space steps follow their core dependencies.
            $this->loadMigrationsFrom(['--path' => $this->application()->make(Migrator::class)->paths(), '--realpath' => true]);
            $this->forgetMigratedAfterRollback();
        }
    }

    /**
     * RefreshDatabase suites build the schema once per process: the first test runs `migrate:fresh` and every later one only
     * opens its transaction, instead of Testbench migrating and rolling back through each test. A test whose migration set
     * differs from the migrated one (the generated files and the providers' own migration directories: another module's
     * application) forces a fresh build; otherwise it would find the tables of the module that ran before it.
     */
    private function migrateOncePerProcess(string $directory): void
    {
        $files = $this->application()->make(Migrator::class)->getMigrationFiles([$this->application()->databasePath('migrations'), ...$this->application()->make(Migrator::class)->paths()]);
        ksort($files);
        $fingerprint = hash('sha256', implode("\n", array_map(
            static fn (string $name, string $file): string => $name.':'.hash_file('sha256', $file),
            array_keys($files),
            array_values($files),
        )));

        if (RefreshDatabaseState::$migrated && (self::$migratedSchema !== $fingerprint || ! $this->migrationsStillApplied(array_keys($files)))) {
            ResetRefreshDatabaseState::run();
        }

        self::$migratedSchema = $fingerprint;
        $this->keepsInMemorySchema = $this->usesSqliteInMemoryDatabaseConnection();

        if (is_dir($directory)) {
            load_migration_paths($this->application(), $directory);
        }
    }

    /**
     * Another suite may have wiped or rebuilt the database since this process migrated it (a committed-schema suite, a
     * race test that drops every table): the journal must still hold each migration of this test's set.
     *
     * @param  list<string>  $migrations
     */
    private function migrationsStillApplied(array $migrations): bool
    {
        if ($this->usesSqliteInMemoryDatabaseConnection()) {
            // Testbench calls this before RefreshDatabase restores its saved SQLite connection.
            $connection = $this->application()->make('db')->connection();
            $pdo = RefreshDatabaseState::$inMemoryConnections[$connection->getName() ?? ''] ?? RefreshDatabaseState::$inMemoryConnections[''] ?? null;

            if ($pdo !== null) {
                $connection->setPdo($pdo);
            }
        }

        $repository = $this->application()->make(Migrator::class)->getRepository();
        $ran = $repository->repositoryExists() ? array_values($repository->getRan()) : [];

        return array_diff($migrations, $ran) === [];
    }

    /**
     * RefreshDatabase already rolled the test back; the in-memory connection and its schema serve the next test, and
     * migrateOncePerProcess() rebuilds it when the generated schema differs.
     */
    protected function tearDownInteractsWithMigrations(): void
    {
        if ($this->keepsInMemorySchema && $this->cachedTestMigratorProcessors === []) {
            return;
        }

        parent::tearDownInteractsWithMigrations();
    }

    /**
     * Testbench rolls loaded migrations back on teardown but forgets RefreshDatabase's "migrated" state only for
     * RefreshDatabase suites: after any other suite the next RefreshDatabase test would find an empty database.
     */
    private function forgetMigratedAfterRollback(): void
    {
        if ($this->cachedTestMigratorProcessors !== []) {
            $this->beforeApplicationDestroyed(static fn () => ResetRefreshDatabaseState::run());
        }
    }

    /**
     * A suite without RefreshDatabase builds its own schema, so a guarded PostgreSQL or MySQL database starts empty:
     * tables another suite left behind would otherwise fail the build or its definition-drift check. SQLite is
     * in-memory and already empty.
     */
    private function wipeGuardedDatabase(): void
    {
        $connection = $this->application()->make('db')->connection();

        if (static::usesRefreshDatabaseTestingConcern() || ! in_array($connection->getDriverName(), ['pgsql', 'mysql'], true)) {
            return;
        }

        TestDatabaseGuard::assertSafeForDestructiveWork($this->databaseConnection());
        $this->artisan('db:wipe', ['--force' => true]);
        ResetRefreshDatabaseState::run();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        // PostgreSQL keeps plain functions when the tables are dropped.
        $functions = $connection->select("select p.oid::regprocedure::text as signature from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = current_schema() and p.prokind = 'f' and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')");

        foreach ($functions as $function) {
            $signature = is_object($function) ? ($function->signature ?? null) : null;

            if (is_string($signature)) {
                $connection->statement('drop function if exists '.$signature.' cascade');
            }
        }
    }

    /**
     * The `testing` connection config: a real Postgres connection from the DB_*
     * environment when DB_CONNECTION=pgsql, otherwise SQLite in-memory.
     *
     * @return array<string, mixed>
     */
    protected function databaseConnection(): array
    {
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();

        if (in_array($config['driver'] ?? '', ['pgsql', 'mysql'], true)) {
            TestDatabaseGuard::assertSafeForDestructiveWork($config);
        }

        return $config;
    }
}
