<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\PostgresConnector;
use Packman\Attributes\Internal;
use PDO;
use RuntimeException;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Database\SessionTimeouts;
use Tenant\Postgres\Internal\Database\TargetConnectionRunner;
use Tenant\Postgres\SchemaSearchPath;
use Throwable;

/**
 * Physical access to the cluster that hosts a resource database: opens a direct management connection
 * (or reuses the catalog connection on the same server), inspects pg_database, verifies the binding
 * marker and refuses databases that are unsafe to drop.
 */
#[Internal]
final readonly class ClusterTargets
{
    public function __construct(
        private Connection $catalog,
        private ?ClusterRouteResolver $clusters = null,
        private ?ConnectionFactory $connectionFactory = null,
        private ?int $connectTimeoutSeconds = null,
        private ?int $lockTimeoutMs = null,
        private ?int $statementTimeoutMs = null,
    ) {}

    public function assertSafeToDrop(Connection $target, string $databaseName, string $liveOid): void
    {
        if (! PostgresIdentifier::isValid($databaseName)) {
            throw new ClaimUnavailable('Invalid physical identifier.');
        }

        $row = $target->selectOne(<<<'SQL'
            SELECT
                d.oid AS oid,
                d.datistemplate AS datistemplate,
                pg_catalog.current_database() AS current_db,
                EXISTS (
                    SELECT 1 FROM pg_catalog.pg_prepared_xacts WHERE database = ?
                ) AS has_prepared_xacts,
                EXISTS (
                    SELECT 1 FROM pg_catalog.pg_replication_slots WHERE datoid = d.oid OR database = ?
                ) AS has_replication_slots,
                EXISTS (
                    SELECT 1 FROM pg_catalog.pg_subscription WHERE subdbid = d.oid
                ) AS has_subscriptions
            FROM pg_catalog.pg_database AS d
            WHERE d.datname = ?
            SQL, [$databaseName, $databaseName, $databaseName]);

        if (! is_object($row)) {
            throw new ClaimUnavailable('Original database disappeared before safety checks.');
        }

        $oidRaw = DbRow::raw($row, 'oid');
        if ((! is_int($oidRaw) && ! is_string($oidRaw)) || (string) $oidRaw !== $liveOid) {
            throw new ClaimUnavailable('Original database OID changed before DROP.');
        }

        if (DbRow::bool($row, 'datistemplate')) {
            throw new ResourceQuarantined('Refusing to drop a template database.');
        }

        if (DbRow::optStr($row, 'current_db') === $databaseName) {
            throw new ResourceQuarantined('Refusing to drop the active management database.');
        }

        if (DbRow::bool($row, 'has_prepared_xacts')) {
            throw new ResourceQuarantined('Refusing to drop database with open prepared transactions.');
        }

        if (DbRow::bool($row, 'has_replication_slots')) {
            throw new ResourceQuarantined('Refusing to drop database with active replication slots.');
        }

        if (DbRow::bool($row, 'has_subscriptions')) {
            throw new ResourceQuarantined('Refusing to drop database with active logical replication subscriptions.');
        }
    }

    public function verifyMarker(
        string $clusterId,
        string $databaseName,
        string $resourceRef,
        string $incarnation,
        string $recoveryGeneration,
    ): void {
        if ($this->clusters !== null) {
            $route = $this->clusters->route($clusterId)->managementRouteFor($databaseName);
        } else {
            $route = DbRow::configMap($this->catalog);
            $route['database'] = $databaseName;
        }
        $route = PostgresRoute::withConnectionDefaults($route, DbRow::configMap($this->catalog));
        if (! PostgresRoute::isDirect($route)) {
            throw new ClaimUnavailable('Target management route must be direct and non-persistent.');
        }
        $route = SessionTimeouts::withConnectTimeout($route, $this->connectTimeoutSeconds);

        try {
            $pdo = (new PostgresConnector)->connect($route);
        } catch (Throwable $failure) {
            throw new ClaimUnavailable([new RuntimeException('Target physical database marker could not be inspected.', 0, $failure)]);
        }

        try {
            SchemaSearchPath::default()->apply($pdo);
            $markers = SessionTimeouts::runOnPdo(
                $pdo,
                $this->lockTimeoutMs,
                $this->statementTimeoutMs,
                static function () use ($pdo): array|false {
                    $stmt = $pdo->query('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding');

                    return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;
                },
                restore: false,
            );
        } catch (Throwable $failure) {
            throw new ClaimUnavailable([new RuntimeException('Target physical database marker could not be verified.', 0, $failure)]);
        } finally {
            SchemaSearchPath::resetQuietly($pdo);
            $pdo = null;
        }

        $expectedMarker = [
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];
        if ($markers !== [$expectedMarker]) {
            throw new ClaimUnavailable('Target physical database marker does not match unactivated resource.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public function run(string $clusterId, Closure $work): mixed
    {
        if ($this->clusters === null) {
            return SessionTimeouts::runOnConnection(
                $this->catalog,
                $this->lockTimeoutMs,
                $this->statementTimeoutMs,
                $work,
                restore: true,
            );
        }

        $connectionFactory = null;
        if ($this->connectionFactory !== null) {
            $connectionFactory = $this->connectionFactory->make(...);
        }

        return TargetConnectionRunner::run(
            $this->catalog,
            $this->clusters->route($clusterId)->managementRouteFor(),
            'tenant-pg-cluster-lifecycle',
            $work,
            connectionFactory: $connectionFactory,
            onInvalid: static fn (string $message): ClaimUnavailable => new ClaimUnavailable($message),
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            lockTimeoutMs: $this->lockTimeoutMs,
            statementTimeoutMs: $this->statementTimeoutMs,
        );
    }

    public function databaseOn(Connection $target, string $database): ?object
    {
        if (! PostgresIdentifier::isValid($database)) {
            throw new ClaimUnavailable('Invalid physical identifier.');
        }

        $row = $target->selectOne('SELECT oid, datistemplate FROM pg_catalog.pg_database WHERE datname = ?', [$database]);

        return is_object($row) ? $row : null;
    }

    public function database(string $database, ?string $clusterId = null): ?object
    {
        if ($clusterId === null || $this->clusters === null) {
            return $this->databaseOn($this->catalog, $database);
        }

        return $this->run(
            $clusterId,
            fn (Connection $target): ?object => $this->databaseOn($target, $database),
        );
    }

    public function backendActive(string $clusterId, mixed $pid, ?string $started): bool
    {
        if ($pid === null || $started === null) {
            return false;
        }

        return $this->run(
            $clusterId,
            static fn (Connection $target): bool => $target->selectOne(
                'SELECT pid FROM pg_stat_activity WHERE pid = ? AND backend_start::text = ?',
                [$pid, $started],
            ) !== null,
        );
    }
}
