<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Illuminate\Support\Env;
use Packman\Attributes\Internal;
use Packman\Testkit\Data\Database\TestDatabaseIdentity as PackmanTestDatabaseIdentity;
use Packman\Testkit\Exceptions\Database\UnsafeTestDatabaseException as PackmanUnsafeTestDatabaseException;
use Packman\Testkit\Support\Database\TestDatabaseGuard as PackmanTestDatabaseGuard;
use PDO;
use Stringable;

/**
 * Fail-closed identification of a disposable PostgreSQL or MySQL test database.
 *
 * Delegates dangerous-name and destructive opt-in validation to {@see PackmanTestDatabaseGuard}
 * while enforcing Chatom's local-host allowlist, `APP_ENV=testing`, and live `current_database()` verification.
 */
#[Internal]
final class TestDatabaseGuard
{
    public const string OPT_IN_ENV = 'CHATOM_TEST_DESTRUCTIVE_OPT_IN';

    public const string PACKMAN_OPT_IN_ENV = 'PACKMAN_TEST_DESTRUCTIVE_OPT_IN';

    public const string SQLITE_SKIP_REASON = 'PostgreSQL concurrency proof requires DB_CONNECTION=pgsql with independent backend sessions; SQLite cannot provide that proof.';

    public const string PGSQL_ONLY_REASON = 'PostgreSQL-only proof (independent backend sessions / pg-specific SQL); not applicable on this driver.';

    /** @var list<string> */
    private const array SYSTEM_DATABASES = ['postgres', 'template0', 'template1', 'mysql', 'information_schema', 'performance_schema', 'sys'];

    /** @var list<string> */
    private const array ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', 'pgsql', 'postgres', 'mysql'];

    /**
     * Name of the database this process uses. A parallel run (`DB_PARALLEL` in scripts/db-test-env.sh) creates one database per
     * worker, named `<base>_w<token>_test` after the base one (the `_test` suffix is part of every guard); `CHATOM_TEST_DB_PER_PROCESS=1` opts in to that suffix.
     */
    private static function databaseName(string $default): string
    {
        $database = self::envValue('DB_DATABASE') !== '' && self::envValue('DB_DATABASE') !== '0' ? self::envValue('DB_DATABASE') : $default;
        $token = self::envValue('TEST_TOKEN');

        if (preg_match('/^[0-9]+$/', $token) !== 1) {
            return $database;
        }

        // A ParaTest worker shares its database with every other worker unless the run created one per worker.
        if (self::envValue('CHATOM_TEST_DB_PER_PROCESS') !== '1') {
            throw new UnsafeTestDatabaseException(
                'Parallel workers need one database each: run scripts/test-db.sh (DB_PARALLEL=N) or run the suite serially.',
            );
        }

        return preg_replace('/_test$/', '', $database).'_w'.$token.'_test';
    }

    public static function isPostgresProfile(): bool
    {
        return self::envValue('DB_CONNECTION') === 'pgsql';
    }

    /**
     * @return array<string, mixed>
     */
    public static function connectionConfigFromEnvironment(): array
    {
        if (self::envValue('DB_CONNECTION') === 'mysql') {
            return [
                'driver' => 'mysql',
                'host' => (self::envValue('DB_HOST') !== '' && self::envValue('DB_HOST') !== '0' ? self::envValue('DB_HOST') : '127.0.0.1'),
                'port' => (int) ((self::envValue('DB_PORT') !== '' && self::envValue('DB_PORT') !== '0' ? self::envValue('DB_PORT') : '3306')),
                'database' => self::databaseName('chatom_test'),
                'username' => (self::envValue('DB_USERNAME') !== '' && self::envValue('DB_USERNAME') !== '0' ? self::envValue('DB_USERNAME') : 'root'),
                'password' => self::envValue('DB_PASSWORD'),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
            ];
        }

        if (! self::isPostgresProfile()) {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];
        }

        return [
            'driver' => 'pgsql',
            'host' => self::envValue('DB_HOST') !== '' ? self::envValue('DB_HOST') : '127.0.0.1',
            'port' => (int) (self::envValue('DB_PORT') !== '' ? self::envValue('DB_PORT') : '5432'),
            'database' => self::databaseName('chatom_test'),
            'username' => self::envValue('DB_USERNAME') !== '' ? self::envValue('DB_USERNAME') : 'postgres',
            'password' => self::envValue('DB_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function assertConfiguredIdentity(array $config): void
    {
        self::assertTestingEnvironment();
        $optIn = self::hasDestructiveOptIn();

        if (! $optIn) {
            throw new UnsafeTestDatabaseException(
                'Refusing destructive work: missing test-only opt-in '.self::OPT_IN_ENV.'=1 or '.self::PACKMAN_OPT_IN_ENV.'=1.',
            );
        }

        $driver = self::configurationString($config['driver'] ?? '');

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new UnsafeTestDatabaseException(
                'Refusing destructive work against the repository default non-server profile (driver ['.$driver.']).',
            );
        }

        $database = self::configurationString($config['database'] ?? '');
        $host = self::configurationString($config['host'] ?? '');
        $port = self::configurationInteger($config['port'] ?? 0);

        if ($database === '' || in_array(strtolower($database), self::SYSTEM_DATABASES, true)) {
            throw new UnsafeTestDatabaseException(
                "Refusing destructive work against system or empty database [{$database}].",
            );
        }

        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new UnsafeTestDatabaseException(
                "Refusing destructive work against host [{$host}]: not a positively identified local test endpoint.",
            );
        }

        if (preg_match('/^[a-z][a-z0-9_]*_test(?:_[a-z0-9]+)?$/', $database) !== 1) {
            throw new UnsafeTestDatabaseException(
                "Refusing destructive work against database [{$database}]: name is not a positively identified test identity.",
            );
        }

        self::assertPackmanSafe($driver, $host, $port, $database, $optIn);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function assertSafeForDestructiveWork(array $config): TestDatabaseIdentity
    {
        return self::probeLiveIdentity($config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function probeLiveIdentity(array $config): TestDatabaseIdentity
    {
        self::assertConfiguredIdentity($config);
        $mysql = $config['driver'] === 'mysql';
        $pdo = self::connect($config);

        try {
            $current = self::configurationString(PdoQuery::run($pdo, $mysql ? 'select database()' : 'select current_database()')->fetchColumn());
            $version = self::configurationString(PdoQuery::run($pdo, $mysql ? 'select version()' : 'show server_version')->fetchColumn());
            $pid = self::configurationInteger(PdoQuery::run($pdo, $mysql ? 'select connection_id()' : 'select pg_backend_pid()')->fetchColumn());
        } finally {
            unset($pdo);
        }

        $database = self::configurationString($config['database']);

        if ($current !== $database) {
            throw new UnsafeTestDatabaseException(
                "Live current_database() [{$current}] does not match configured test identity [{$database}]. A name suffix alone is insufficient.",
            );
        }

        if (! self::isTestDatabaseName($current) || in_array(strtolower($current), self::SYSTEM_DATABASES, true)) {
            throw new UnsafeTestDatabaseException(
                "Live current_database() [{$current}] is not a positively identified test identity.",
            );
        }

        $host = self::configurationString($config['host']);
        $port = self::configurationInteger($config['port']);
        self::assertPackmanSafe($mysql ? 'mysql' : 'pgsql', $host, $port, $current, self::hasDestructiveOptIn());

        return new TestDatabaseIdentity(
            driver: $mysql ? 'mysql' : 'pgsql',
            host: $host,
            port: $port,
            database: $database,
            currentDatabase: $current,
            serverVersion: $version,
            probeBackendPid: $pid,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function connect(array $config): PDO
    {
        $dsn = sprintf(
            $config['driver'] === 'mysql' ? 'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4' : 'pgsql:host=%s;port=%d;dbname=%s',
            self::configurationString($config['host']),
            self::configurationInteger($config['port']),
            self::configurationString($config['database']),
        );

        return new PDO($dsn, self::configurationString($config['username']), self::configurationString($config['password']), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function isTestDatabaseName(string $name): bool
    {
        if (preg_match('/^[a-z][a-z0-9_]*_test(?:_[a-z0-9]+)?$/', $name) !== 1) {
            return false;
        }

        $normalized = (string) preg_replace('/(_test)_[a-z0-9]+$/', '$1', $name);

        try {
            PackmanTestDatabaseGuard::assertSafe(
                new PackmanTestDatabaseIdentity(
                    driver: 'pgsql',
                    host: '127.0.0.1',
                    port: 5432,
                    database: $normalized,
                    username: 'test',
                ),
                optInOverride: true,
            );
        } catch (PackmanUnsafeTestDatabaseException) {
            return false;
        }

        return true;
    }

    public static function envValue(string $key): string
    {
        $value = Env::get($key, getenv($key));

        return is_string($value) ? $value : '';
    }

    private static function hasDestructiveOptIn(): bool
    {
        return self::envValue(self::OPT_IN_ENV) === '1'
            || self::envValue(self::PACKMAN_OPT_IN_ENV) === '1'
            || Env::get(self::PACKMAN_OPT_IN_ENV) === true;
    }

    private static function assertPackmanSafe(string $driver, string $host, int $port, string $database, bool $optIn): void
    {
        $normalized = (string) preg_replace('/(_test)_[a-z0-9]+$/', '$1', $database);

        try {
            PackmanTestDatabaseGuard::assertDestructiveSafe(
                new PackmanTestDatabaseIdentity(
                    driver: $driver,
                    host: $host,
                    port: $port,
                    database: $normalized,
                    username: 'test',
                ),
                optInOverride: $optIn,
            );
        } catch (PackmanUnsafeTestDatabaseException $exception) {
            throw new UnsafeTestDatabaseException($exception->getMessage(), $exception->getCode(), previous: $exception);
        }
    }

    private static function configurationString(mixed $value): string
    {
        if ($value === null || is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnsafeTestDatabaseException('Refusing destructive work: invalid database configuration value.');
    }

    private static function configurationInteger(mixed $value): int
    {
        if ($value === null || is_scalar($value)) {
            return (int) $value;
        }

        throw new UnsafeTestDatabaseException('Refusing destructive work: invalid database configuration value.');
    }

    private static function assertTestingEnvironment(): void
    {
        $env = self::envValue('APP_ENV');

        if ($env !== 'testing') {
            throw new UnsafeTestDatabaseException(
                "Refusing destructive work: APP_ENV is [{$env}], expected [testing].",
            );
        }
    }
}
