<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Sealed base class for tenant database migrations.
 * Enforces null $connection, target database allowlist matching, and strict
 * transaction-scoped SET LOCAL ROLE switching to the owning schema role.
 */
abstract class FlexTenantMigration extends Migration
{
    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    /** Must remain null so the active tenant or template connection is never overridden. */
    protected $connection = null;

    private ?int $manifestLockTimeoutMs = null;

    private ?int $manifestStatementTimeoutMs = null;

    /** Neutral regex for tenant and golden-template database names (overridable via allowedDatabasePattern()). */
    public const string DEFAULT_ALLOWED_DB_PATTERN = '/\A(?:acc_[0-9a-f]{16,64}|template_[a-z][a-z0-9_]*_v[0-9]+)\z/';

    /** A template build runs on the private staging database for this exact published version. */
    final public function up(?string $publishedTemplate = null): void
    {
        $db = $this->resolveConnection();
        $this->assertTargetDatabaseAllowed($db, $publishedTemplate);
        $owner = self::assertSafeIdentifier($this->ownerRole(), 'ownerRole');
        $schema = self::assertSafeIdentifier($this->targetSchema(), 'targetSchema');

        $lockLiteral = $this->manifestLockTimeoutMs !== null ? $this->manifestLockTimeoutMs.'ms' : '5s';
        $stmtLiteral = $this->manifestStatementTimeoutMs !== null ? $this->manifestStatementTimeoutMs.'ms' : '60s';

        if ($this->withinTransaction === false) {
            $this->applyMigrationGuards($db, $owner, $lockLiteral, $stmtLiteral, false);
            try {
                $this->upTenant($db, new RlsPolicyBuilder($db, $schema));
            } finally {
                $this->resetMigrationGuards($db);
            }

            return;
        }

        $this->applyMigrationGuards($db, $owner, $lockLiteral, $stmtLiteral, true);

        $this->upTenant($db, new RlsPolicyBuilder($db, $schema));
    }

    final public function down(): void
    {
        $db = $this->resolveConnection();
        $this->assertTargetDatabaseAllowed($db);
        MigrationDownGuard::assertAllowed(
            connection: $this->resolveConnectionName($db),
            config: $this->migrationDownGuardConfig(),
            dbConnection: $db,
        );
        $owner = self::assertSafeIdentifier($this->ownerRole(), 'ownerRole');

        if ($this->withinTransaction === false) {
            $db->statement(sprintf('SET ROLE "%s"', $owner));
            try {
                $this->downTenant($db);
            } finally {
                $db->statement('RESET ROLE');
            }

            return;
        }

        $db->statement(sprintf('SET LOCAL ROLE "%s"', $owner));
        $this->downTenant($db);
    }

    /**
     * Binds manifest-specified `max_lock_timeout_ms` and `max_statement_timeout_ms` so
     * `up()` does not overwrite executor timeouts with hardcoded defaults.
     */
    final public function withTimeouts(int $lockTimeoutMs, int $statementTimeoutMs): static
    {
        if ($lockTimeoutMs < 1 || $lockTimeoutMs > 60000) {
            throw new InvalidArgumentException("lockTimeoutMs must be within [1..60000]; got {$lockTimeoutMs}.");
        }
        if ($statementTimeoutMs < 1 || $statementTimeoutMs > 3600000) {
            throw new InvalidArgumentException("statementTimeoutMs must be within [1..3600000]; got {$statementTimeoutMs}.");
        }

        $this->manifestLockTimeoutMs = $lockTimeoutMs;
        $this->manifestStatementTimeoutMs = $statementTimeoutMs;

        return $this;
    }

    /**
     * Optional tenant cell identifier declared by concrete migrations (e.g. crm, files, ai).
     */
    public function cell(): ?string
    {
        return null;
    }

    /**
     * DDL rollout phase: expand, validate, or contract.
     */
    public function ddlPhase(): string
    {
        return 'expand';
    }

    public function ownerRoleName(): string
    {
        return $this->ownerRole();
    }

    public function targetSchemaName(): string
    {
        return $this->targetSchema();
    }

    /**
     * Owning cluster schema-owner role granted to the active migrator login.
     */
    abstract protected function ownerRole(): string;

    /**
     * Target PostgreSQL schema owned by this migration.
     */
    abstract protected function targetSchema(): string;

    abstract protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void;

    abstract protected function downTenant(ConnectionInterface $db): void;

    protected function allowedDatabasePattern(): string
    {
        return self::DEFAULT_ALLOWED_DB_PATTERN;
    }

    protected function migrationDownGuardConfig(): ?MigrationDownGuardConfig
    {
        return null;
    }

    protected function resolveTenantConnection(): ConnectionInterface
    {
        $connectionName = $this->getConnection();
        $container = $this->resolveContainer();

        if ($container instanceof Container) {
            if ($container->bound('migrator')) {
                return $container->make('migrator')->resolveConnection($connectionName);
            }

            if ($container->bound('db')) {
                return $container->make('db')->connection($connectionName);
            }
        }

        if (class_exists(DB::class) && DB::getFacadeRoot() !== null) {
            return DB::connection($connectionName);
        }

        throw new LogicException('No tenant database connection is available.');
    }

    private function resolveConnectionName(ConnectionInterface $db): string
    {
        if (method_exists($db, 'getName')) {
            $name = $db->getName();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        $connectionName = $this->getConnection();
        if (is_string($connectionName) && $connectionName !== '') {
            return $connectionName;
        }

        $container = $this->resolveContainer();
        if ($container instanceof Container) {
            if ($container->bound('migrator')) {
                $migrator = $container->make('migrator');
                $migratorConnection = $migrator->getConnection();
                if (is_string($migratorConnection) && $migratorConnection !== '') {
                    return $migratorConnection;
                }
            }

            if ($container->bound('db')) {
                $defaultConnection = $container->make('db')->getDefaultConnection();
                if ($defaultConnection !== '') {
                    return $defaultConnection;
                }
            }
        }

        if (class_exists(DB::class) && DB::getFacadeRoot() !== null) {
            $defaultConnection = DB::getDefaultConnection();
            if ($defaultConnection !== '') {
                return $defaultConnection;
            }
        }

        return 'default';
    }

    private function resolveContainer(): mixed
    {
        if (function_exists('app')) {
            return app();
        }

        return class_exists(Container::class) ? Container::getInstance() : null;
    }

    private function resolveConnection(): ConnectionInterface
    {
        if ($this->connection !== null) {
            throw new LogicException('FlexTenantMigration::$connection must remain null.');
        }

        return $this->resolveTenantConnection();
    }

    /**
     * Prepared statements cannot carry multiple commands. set_config applies
     * role, lock_timeout, and statement_timeout in one round trip.
     */
    private function applyMigrationGuards(
        ConnectionInterface $db,
        string $owner,
        string $lockLiteral,
        string $stmtLiteral,
        bool $local,
    ): void {
        $localSql = $local ? 'true' : 'false';
        $db->statement(
            sprintf(
                'SELECT pg_catalog.set_config(\'role\', CAST(? AS text), %1$s), pg_catalog.set_config(\'lock_timeout\', CAST(? AS text), %1$s), pg_catalog.set_config(\'statement_timeout\', CAST(? AS text), %1$s)',
                $localSql,
            ),
            [$owner, $lockLiteral, $stmtLiteral],
        );
    }

    /**
     * RESET has no set_config equivalent. PDO::exec accepts this simple-query script;
     * a prepared statement does not.
     */
    private function resetMigrationGuards(ConnectionInterface $db): void
    {
        $db->unprepared('RESET statement_timeout; RESET lock_timeout; RESET ROLE');
    }

    private function assertTargetDatabaseAllowed(ConnectionInterface $db, ?string $publishedTemplate = null): void
    {
        $name = $db->getDatabaseName();
        if ($name === '') {
            $row = $db->selectOne('SELECT pg_catalog.current_database() AS db_name');
            $rawName = is_object($row) ? ($row->db_name ?? '') : (is_array($row) ? ($row['db_name'] ?? '') : '');
            $name = is_string($rawName) ? $rawName : '';
        }

        if ($publishedTemplate !== null) {
            if ($name !== $publishedTemplate.'_build'
                || preg_match('/\A(?:template_[a-z][a-z0-9_]*_v|[a-z][a-z0-9_]*_test_[0-9a-f]{8}_tpl_v)[1-9][0-9]*\z/', $publishedTemplate) !== 1) {
                throw new LogicException(sprintf('Database "%s" is not the staging database for template "%s".', $name, $publishedTemplate));
            }
            $name = $publishedTemplate;
        }

        if ($name === '' || preg_match($this->allowedDatabasePattern(), $name) !== 1) {
            throw new LogicException(sprintf('Refusing to run tenant migration on non-tenant database "%s".', $name));
        }
    }

    private static function assertSafeIdentifier(string $identifier, string $label): string
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid PostgreSQL identifier for %s: "%s".', $label, $identifier));
        }

        return $identifier;
    }
}
