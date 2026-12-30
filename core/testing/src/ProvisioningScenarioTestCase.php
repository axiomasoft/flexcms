<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class ProvisioningScenarioTestCase extends TestCase
{
    /** @var list<string> */
    private array $created = [];

    protected ?GuardedPostgresProvisioner $provisioner = null;

    protected ?PostgresCatalog $catalog = null;

    abstract protected function guardConfig(): TestGuardConfig;

    protected function setUp(): void
    {
        parent::setUp();
        $guard = $this->guardConfig();
        $host = self::environment('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $guard->runId();
        $password = getenv('TEST_PGPASSWORD');
        $this->catalog = $this->createCatalog(
            $host,
            self::environment('TEST_PGPORT'),
            self::environment('TEST_PGMAINTENANCE_DB'),
            self::environment('TEST_PGUSERNAME'),
            is_string($password) ? $password : '',
        );
        $this->provisioner = new GuardedPostgresProvisioner($guard, $this->catalog, new TestRunJournal($guard));
    }

    protected function createCatalog(
        string $host,
        string $port,
        string $database,
        string $username,
        #[\SensitiveParameter] string $password,
    ): PostgresCatalog {
        $pdo = null;

        return new PostgresCatalog($host, static function () use (&$pdo, $host, $port, $database, $username, $password): PDO {
            if ($pdo instanceof PDO) {
                return $pdo;
            }
            if (! TestGuardConfig::validHost($host)
                || preg_match('/\A[0-9]{1,5}\z/', $port) !== 1 || (int) $port < 1 || (int) $port > 65535
                || preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $database) !== 1 || $username === '') {
                throw new UnsafeDatabaseTargetException('Invalid or missing explicit PostgreSQL admin connection settings.');
            }
            $conn = new PDO(
                'pgsql:host='.$host.';port='.$port.';dbname='.$database.';connect_timeout=5',
                $username,
                $password,
                [Pgsql::ATTR_DISABLE_PREPARES => true, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $result = $conn->query('SELECT pg_catalog.current_database() AS database, session_user AS login, current_user AS role');
            $row = $result === false ? false : $result->fetch(PDO::FETCH_ASSOC);
            if (! is_array($row) || ($row['database'] ?? null) !== $database || ($row['login'] ?? null) !== $username || ($row['role'] ?? null) !== $username) {
                throw new RuntimeException('PostgreSQL database or login privileges do not match the configured identity.');
            }
            if ($conn->exec("SET statement_timeout = '15s'; SET lock_timeout = '5s'") === false) {
                throw new RuntimeException('Cannot set bounded PostgreSQL admin timeouts.');
            }
            $pdo = $conn;

            return $pdo;
        });
    }

    final protected function createDatabase(string $name, string $template = 'template0'): void
    {
        if ($this->provisioner === null) {
            throw new RuntimeException('Provisioner is not initialized; ensure parent::setUp() ran.');
        }
        $this->provisioner->create($name, $template);
        $this->created[] = $name;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->provisioner !== null) {
                foreach (array_reverse($this->created) as $name) {
                    $this->provisioner->drop($name, $name);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    private static function environment(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException('Required PostgreSQL acceptance variable missing: '.$name);
        }

        return $value;
    }
}
