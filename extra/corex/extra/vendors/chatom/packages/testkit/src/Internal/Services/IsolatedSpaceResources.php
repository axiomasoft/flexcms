<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Named connections for isolation proof. SQLite uses disposable files
 * (the supported SQLite profile). PostgreSQL uses a dedicated schema on the
 * guarded test database. Neither mutates `database.default`.
 */
#[Internal]
final class IsolatedSpaceResources
{
    /** @var list<string> */
    private array $sqliteFiles = [];

    /** @var list<string> */
    private array $sqliteConnections = [];

    /** @var list<array{connection: string, schema: string}> */
    private array $postgresSchemas = [];

    public function ownsSqlite(string $name): bool
    {
        return in_array($name, $this->sqliteConnections, true);
    }

    public function register(string $name): void
    {
        if (TestDatabaseGuard::isPostgresProfile()) {
            $this->registerPostgresSchema($name);

            return;
        }

        $this->registerSqliteFile($name);
    }

    public function forget(string $name): void
    {
        DB::purge($name);
        config()->offsetUnset("database.connections.{$name}");
    }

    public function tearDown(): void
    {
        try {
            foreach ($this->postgresSchemas as $entry) {
                try {
                    DB::connection($entry['connection'])->statement(
                        'DROP SCHEMA IF EXISTS '.$entry['schema'].' CASCADE',
                    );
                } catch (Throwable) {
                }

                $this->forget($entry['connection']);
            }
        } finally {
            $this->postgresSchemas = [];

            foreach ($this->sqliteConnections as $name) {
                $this->forget($name);
            }

            $this->sqliteConnections = [];

            foreach ($this->sqliteFiles as $path) {
                if (is_file($path)) {
                    File::delete($path);
                }
            }

            $this->sqliteFiles = [];
        }
    }

    private function registerSqliteFile(string $name): void
    {
        $path = sys_get_temp_dir().'/chatom_'.$name.'_'.uniqid('', true).'.sqlite';
        File::put($path, '');
        $this->sqliteFiles[] = $path;
        $this->sqliteConnections[] = $name;

        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        DB::purge($name);
        DB::reconnect($name);
    }

    private function registerPostgresSchema(string $name): void
    {
        $schema = 'chatom_'.$name.'_'.bin2hex(random_bytes(4));
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();
        TestDatabaseGuard::assertSafeForDestructiveWork($config);
        $config['search_path'] = $schema;

        config()->set("database.connections.{$name}", $config);
        DB::purge($name);
        DB::connection($name)->statement('CREATE SCHEMA IF NOT EXISTS '.$schema);
        $this->postgresSchemas[] = ['connection' => $name, 'schema' => $schema];
    }
}
