<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Contracts\Provisioning\ResourceBindings;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRoutePolicy;
use Tenant\Postgres\Data\Provisioning\PostgresOwnerOptions;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Data\Provisioning\TemplateTrust;
use Tenant\Postgres\Internal\Binding\CatalogResourceBindings;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Claim\ClaimReceiptStore;
use Tenant\Postgres\Internal\Claim\ClaimResource;
use Tenant\Postgres\Internal\Claim\ClaimWithPool;
use Tenant\Postgres\Internal\Claim\ProvisionJournal;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\MarkerWriter;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\SessionTimeouts;
use Tenant\Postgres\Internal\Database\TemplateClonePostgreSQLManager;
use Tenant\Postgres\Internal\Database\TemplateDatabaseLock;
use Tenant\Postgres\Internal\Database\TemplateIntegrityLock;
use Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier;
use Tenant\Postgres\Internal\Lifecycle\LifecycleJournal;
use Tenant\Postgres\Internal\Pool\PendingPool;

/** Public composition root for the PostgreSQL owner: claims, binding verification and optional lifecycle/recovery adapters. */
#[Api(since: '1.0')]
final class PostgresFactory
{
    /**
     * @param  Closure(object): array<string, mixed>  $runtimeRoute
     * @param  (Closure(array<string, mixed>): \PDO)|null  $connector
     */
    public static function bindings(
        Connection $catalog,
        Closure $runtimeRoute,
        RecoveryAnchor $anchor,
        ?ClusterRouteResolver $clusters = null,
        ?Closure $connector = null,
    ): ResourceBindings {
        $runtimeRoute = self::frozenRoute($catalog, $runtimeRoute, $clusters);

        return new CatalogResourceBindings(
            $catalog,
            $runtimeRoute,
            new PostgresBindingVerifier($catalog, $runtimeRoute, $anchor, clusters: $clusters, connector: $connector),
        );
    }

    /**
     * @param  array<string, string>  $trustedKeys
     * @param  (Closure(array<string, mixed>): \PDO)|null  $connector
     * @param  (Closure(): int)|null  $clock
     * @param  (Closure(): string)|string|null  $expectedRecoveryGeneration
     */
    public static function runtimeVerifier(
        array $trustedKeys,
        ?Closure $connector = null,
        ?Closure $clock = null,
        Closure|string|null $expectedRecoveryGeneration = null,
        ?SignedRoutePolicy $policy = null,
    ): RuntimePostgresBindingVerifier {
        return new RuntimePostgresBindingVerifier($trustedKeys, $connector, $clock, $expectedRecoveryGeneration, $policy);
    }

    public static function lockTemplate(Connection $connection, string $templateDatabase, string $managementRole): void
    {
        TemplateDatabaseLock::lock($connection, $templateDatabase, $managementRole);
    }

    /** @param Closure(object): array<string, mixed> $runtimeRoute Restricted owner route, no caller routing.
     * @param Closure(string): string $databaseNameFor Trusted allocation naming policy.
     * @param ?Closure(string, object, object): bool $retentionPolicy Explicit selected policy; absent refuses.
     * @param array<string, string> $templateMarker Exact trusted template marker. */
    public static function owner(
        Connection $catalog,
        ConnectionResolverInterface $connections,
        TemplateTrust $trust,
        Closure $runtimeRoute,
        Closure $databaseNameFor,
        string $runtimeRole,
        array $templateMarker,
        ?ArchiveStore $archives = null,
        ?RecoveryAnchor $anchor = null,
        ?Closure $retentionPolicy = null,
        ?ClusterRouteResolver $clusters = null,
        ?PostgresOwnerOptions $options = null,
    ): ProvisioningOwner {
        $name = $catalog->getName();
        if (! is_string($name) || $name === '' || $connections->connection($name) !== $catalog) {
            throw new InvalidArgumentException('Owner catalog must use one connection.');
        }
        $options ??= new PostgresOwnerOptions;
        $factory = $options->connectionFactory ?? new ConnectionFactory(new Container);
        $management = PostgresRoute::enforceNonPersistent(DbRow::configMap($catalog));
        $runtimeRoute = self::frozenRoute($catalog, $runtimeRoute, $clusters);
        $defaultIntegrity = new TemplateIntegrityVerifier(
            $name,
            new SchemaCatalogueSerializer,
            new TemplateIntegrityLock,
            $trust,
            $connections,
            $factory,
            $clusters,
            $options->connectTimeoutSeconds,
        );
        $qualifyingIntegrity = $options->templateIntegrity ?? $defaultIntegrity;
        $binding = new PostgresBindingVerifier(
            $catalog,
            $runtimeRoute,
            $anchor,
            maintenance: true,
            clusters: $clusters,
            connectTimeoutSeconds: $options->connectTimeoutSeconds,
            lockTimeoutMs: $options->lockTimeoutMs,
            statementTimeoutMs: $options->statementTimeoutMs,
        );
        $verify = static function (object $r) use ($binding, $runtimeRoute): void {
            $binding->verify(new BindingVerificationInput(
                new BindingExpectation(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), DbRow::str($r, 'route_revision')),
                new PhysicalAccess($runtimeRoute($r)),
            ));
        };
        $verifySnapshot = static function (ResourceSnapshot $s) use ($catalog, $verify): void {
            $r = $catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->first() ?? throw new RuntimeException('Unknown original resource');
            if (DbRow::str($r, 'incarnation') !== $s->incarnation || DbRow::str($r, 'database_name') !== $s->databaseName || DbRow::str($r, 'cluster_id') !== $s->clusterId) {
                throw new RuntimeException('Frozen snapshot differs.');
            }
            $verify($r);
        };
        $journal = new ProvisionJournal($catalog, $qualifyingIntegrity, $verifySnapshot, $anchor, $defaultIntegrity);
        $build = static function (Closure $fence, ResourceSnapshot $s) use ($catalog, $defaultIntegrity, $factory, $management, $runtimeRole, $templateMarker, $verifySnapshot, $clusters, $options): TemplateClonePostgreSQLManager {
            $generation = $catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->value('recovery_generation');
            if (! is_string($generation)) {
                throw new RuntimeException('Missing recovery generation.');
            }
            $clusterManagement = $clusters?->route($s->clusterId)->managementRouteFor() ?? $management;
            $markerConfig = SessionTimeouts::withConnectTimeout($clusterManagement, $options->connectTimeoutSeconds);
            $writer = new MarkerWriter($factory, $markerConfig, $runtimeRole, $generation, $templateMarker, $fence);

            return new TemplateClonePostgreSQLManager(
                $catalog,
                $defaultIntegrity,
                $verifySnapshot,
                $writer->stamp(...),
                $fence,
                $clusters !== null ? $clusterManagement : null,
                static fn (array $route, string $connectionName): Connection => $factory->make($route, $connectionName),
                $options->cloneStrategy,
                $options->connectTimeoutSeconds,
                $options->lockTimeoutMs,
                $options->statementTimeoutMs,
            );
        };
        $claimStrategy = $options->claim ?? new ClaimResource($name, $qualifyingIntegrity, $connections, $options->maxClaimAttempts);
        $claims = new ClaimReceiptStore($catalog, $claimStrategy, $verify, $anchor);
        $pool = new PendingPool($catalog, $qualifyingIntegrity, $journal, $build, $verifySnapshot, $databaseNameFor, $anchor);
        $lifecycle = new LifecycleJournal(
            $catalog,
            $verify,
            $archives,
            $anchor,
            $retentionPolicy,
            clusters: $clusters,
            forceDropOnDelete: $options->forceDropOnDelete,
            connectionFactory: $factory,
            connectTimeoutSeconds: $options->connectTimeoutSeconds,
            lockTimeoutMs: $options->lockTimeoutMs,
            statementTimeoutMs: $options->statementTimeoutMs,
        );

        $makeOperator = Closure::bind(
            static fn (
                Connection $cat,
                LifecycleJournal $life,
                Closure $mgmtRoute,
                string $role,
                Closure $rtRoute,
                ?ClusterRouteResolver $clusterCatalog,
                ConnectionFactory $connectionFactory,
                ?int $connectTimeoutSeconds,
                ?int $lockTimeoutMs,
                ?int $statementTimeoutMs,
            ): RecoveryOperator => new RecoveryOperator(
                $cat,
                $life,
                $mgmtRoute,
                $role,
                $rtRoute,
                $clusterCatalog,
                $connectionFactory,
                $connectTimeoutSeconds,
                $lockTimeoutMs,
                $statementTimeoutMs,
            ),
            null,
            RecoveryOperator::class,
        );

        $operator = $makeOperator(
            $catalog,
            $lifecycle,
            static fn (object $r): array => $clusters?->route(DbRow::str($r, 'cluster_id'))->managementRouteFor(DbRow::str($r, 'database_name')) ?? [...$management, 'database' => DbRow::str($r, 'database_name')],
            $runtimeRole,
            $runtimeRoute,
            $clusters,
            $factory,
            $options->connectTimeoutSeconds,
            $options->lockTimeoutMs,
            $options->statementTimeoutMs,
        );

        $makeOwner = Closure::bind(
            static fn (ClaimWithPool $cwp, ClaimReceiptStore $crs, ProvisionJournal $pj, LifecycleJournal $lj, RecoveryOperator $ro): ProvisioningOwner => new ProvisioningOwner($cwp, $crs, $pj, $lj, $ro),
            null,
            ProvisioningOwner::class,
        );

        return $makeOwner(new ClaimWithPool($claims, $pool), $claims, $journal, $lifecycle, $operator);
    }

    /**
     * @param  Closure(object): array<string, mixed>  $hostRoute
     * @return Closure(object): array<string, mixed>
     */
    private static function frozenRoute(Connection $catalog, Closure $hostRoute, ?ClusterRouteResolver $clusters = null): Closure
    {
        $management = DbRow::configMap($catalog);
        if (! PostgresRoute::isDirect($management)) {
            throw new InvalidArgumentException('Owner catalog requires a direct PostgreSQL route.');
        }
        $management = PostgresRoute::enforceNonPersistent($management);

        return static function (object $resource) use ($management, $hostRoute, $clusters): array {
            $route = PostgresRoute::enforceNonPersistent($hostRoute($resource));
            $routePort = PostgresRoute::normalizePort(array_key_exists('port', $route) ? $route['port'] : 5432);
            $routeHost = $route['host'] ?? null;
            if (! PostgresRoute::isDirect($route)
                || ($route['database'] ?? null) !== DbRow::str($resource, 'database_name')
                || $routePort === null) {
                throw new RuntimeException('Unsupported owner route: route must be a direct non-persistent database endpoint.');
            }

            if ($clusters !== null) {
                $expected = $clusters->route(DbRow::str($resource, 'cluster_id'))->runtimeRouteFor(DbRow::str($resource, 'database_name'));
                $expectedPort = PostgresRoute::normalizePort($expected['port'] ?? 5432);
                if ($routeHost !== ($expected['host'] ?? null)
                    || $routePort !== $expectedPort
                    || $route['database'] !== ($expected['database'] ?? null)) {
                    throw new RuntimeException('Unsupported owner route: runtime route does not match cluster catalog.');
                }

                return $route;
            }

            if ($routeHost !== ($management['host'] ?? null)
                || ($routeHost !== null && (! is_string($routeHost) || $routeHost === ''))) {
                throw new RuntimeException('Unsupported owner route: management and runtime must share the frozen server.');
            }

            return $route;
        };
    }
}
