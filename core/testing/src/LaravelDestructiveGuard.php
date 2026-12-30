<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use FlexCMS\Kernel\Database\MigrationDownGuard;
use FlexCMS\Kernel\Database\MigrationDownGuardConfig;
use FlexCMS\Kernel\Database\Sql\SqlStatementAnalyzer;
use FlexCMS\Runtime\PostgresIdentity;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use PDO;
use Throwable;
use WeakMap;

final class LaravelDestructiveGuard
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $attached;

    private ?Application $app = null;

    public function __construct(private readonly TestGuardConfig $config)
    {
        $this->attached = new WeakMap;
    }

    public function register(Application $app): void
    {
        $this->app = $app;
        MigrationDownGuard::configureDefault(new MigrationDownGuardConfig(
            prefix: $this->config->prefix,
            runIdEnvVar: $this->config->runIdEnvVar,
            allowedHostsEnvVar: $this->config->allowedDbHostsEnvVar,
            confirmDbEnvVar: strtoupper($this->config->prefix).'_CONFIRM_DESTRUCTIVE_DB',
        ));

        $app->booting(function (Application $app): void {
            $attach = function (Connection $connection) use ($app): void {
                if (isset($this->attached[$connection])) {
                    return;
                }
                $this->attached[$connection] = true;
                $connection->beforeExecuting(function (string $sql, array $bindings, Connection $db) use ($app): void {
                    if (! $db->pretending()) {
                        $this->checkSql($sql, $db, $app->runningInConsole());
                    }
                });
            };
            if ($app->resolved('db') || $app->resolved(DatabaseManager::class)) {
                foreach ($app->make(DatabaseManager::class)->getConnections() as $existing) {
                    $attach($existing);
                }
            }
            $events = $app->make(Dispatcher::class);
            $events->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event) use ($attach): void {
                $attach($event->connection);
            });
            $events->listen(CommandStarting::class, function (CommandStarting $event) use ($app): void {
                if (in_array($event->command, ['migrate:fresh', 'db:wipe', 'migrate:reset', 'migrate:refresh'], true)) {
                    try {
                        $databaseOption = $event->input->hasOption('database') ? $event->input->getOption('database') : null;
                        $connectionName = is_string($databaseOption) && $databaseOption !== '' ? $databaseOption : null;
                        $target = $app->make(DatabaseManager::class)->connection($connectionName);
                        $this->assertOwned($target, confirm: true);
                    } catch (UnsafeDatabaseTargetException $failure) {
                        self::abort($failure);
                    } catch (Throwable $failure) {
                        self::abort(new UnsafeDatabaseTargetException('Could not verify the Artisan database target.', $failure));
                    }
                }
            });
            // Laravel disables command events by default in the testing environment.
            if ($app->runningInConsole()) {
                $app->make(Kernel::class)->rerouteSymfonyCommandEvents();
            }
        });
    }

    public function assertOwned(Connection $db, bool $confirm = false): void
    {
        if ($this->app !== null && $this->app->bound('env') && $this->app->environment() !== 'testing') {
            throw new UnsafeDatabaseTargetException('Destructive test operations require APP_ENV=testing.');
        }
        $host = $db->getConfig('host');
        $database = $db->getDatabaseName();
        $username = $db->getConfig('username');
        $url = $db->getConfig('url');
        if ($db->getDriverName() !== 'pgsql' || ! is_string($host) || $database === ''
            || ! is_string($username) || $username === '' || (is_string($url) && $url !== '')) {
            throw new UnsafeDatabaseTargetException('Destructive operations require an explicit PostgreSQL endpoint and login.');
        }
        if ($confirm) {
            $confirmVar = strtoupper($this->config->prefix).'_CONFIRM_DESTRUCTIVE_DB';
            $confirmation = getenv($confirmVar);
            if ($confirmation === false) {
                $raw = $_ENV[$confirmVar] ?? ($_SERVER[$confirmVar] ?? null);
                $confirmation = is_string($raw) ? $raw : null;
            }
            TestResourceGuard::assertConfirmed($database, $confirmation !== '' ? $confirmation : null);
        }
        $catalog = new PostgresCatalog($host, static function () use ($db, $database, $username): PDO {
            $pdo = $db->getPdo();
            PostgresIdentity::verify($pdo, $database, $username);

            return $pdo;
        });
        (new TestResourceGuard($this->config, $catalog))->assertOwnedDestructiveTarget($database);
    }

    private function checkSql(string $sql, Connection $db, bool $cli): void
    {
        $tokens = SqlStatementAnalyzer::tokenize($sql);
        try {
            $previous = ';';
            foreach ($tokens as $index => $token) {
                if ($previous === ';' && $token === 'truncate') {
                    $this->assertOwned($db);
                }
                if ($previous === ';' && $token === 'drop' && ($tokens[$index + 1] ?? null) === 'database') {
                    throw new UnsafeDatabaseTargetException('Database teardown must use the guarded provisioner.');
                }
                $previous = $token;
            }
        } catch (UnsafeDatabaseTargetException $failure) {
            if ($cli) {
                self::abort($failure);
            }
            throw $failure;
        }
    }

    public static function abort(UnsafeDatabaseTargetException $failure): never
    {
        error_log($failure->getMessage());
        exit(UnsafeDatabaseTargetException::EXIT_CODE);
    }
}
