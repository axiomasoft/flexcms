<?php

declare(strict_types=1);

namespace Flex\Runtime\Bootstrap;

use Closure;
use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Entitlements\TariffGatePort;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Bus\WireBusTransport;
use Flex\Outbox\Schema\OutboxRoleMap;
use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Entitlements\RedisSignedEntitlementGate;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Tenancy\CellProcessScope;
use Flex\Runtime\Wire\MountedWireIdentity;
use Flex\Runtime\Wire\MountedWireKeys;
use Flex\Wire\Client\CurlWireTransport;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireTransportInterface;
use Flex\Wire\Server\PgAccessEpochFence;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireProtocol;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final class CellRuntimeBindings
{
    /**
     * Registers product-neutral runtime bindings (entitlements, Wire client, process scope, epoch fence) for a cell.
     *
     * @param  array<string, string>  $peers
     * @param  list<string>|null  $cells
     * @param  list<string>  $searchPath
     * @param  (Closure(ScopeContext): void)|null  $assertScopeBound
     * @param  list<string>  $allowedEntitlementKeys
     * @param  list<string>  $uncachedEntitlementKeys
     * @param  list<string>|null  $allowedKeyIds
     * @param  array<string, string>|null  $roleToCellMap
     */
    public static function register(
        Application $app,
        string $cell,
        array $peers,
        string $secretsDir,
        ?string $wirePrefix = null,
        ?array $cells = null,
        ?string $controlPlaneCell = null,
        string $wireSignatureSuffix = 'Context-Sig',
        string $scopeIdClaim = 'scope_id',
        string $scopeModeClaim = 'scope_mode',
        string $gucPrefix = 'cell',
        string $scopeGucNoun = 'scope',
        array $searchPath = ['public'],
        string $envPrefix = 'CELL_',
        string $scopeDeniedErrorCode = 'cell_scope_denied',
        ?Closure $assertScopeBound = null,
        string $entitlementSignaturePrefix = 'entitlement_snapshot:v1:',
        array $allowedEntitlementKeys = [],
        array $uncachedEntitlementKeys = [],
        ?array $allowedKeyIds = null,
        string $entitlementRedisConnection = 'central',
        ?string $entitlementSecretsDir = null,
        ?string $wireSecretsDir = null,
        ?array $roleToCellMap = null,
    ): void {
        $baseDir = rtrim($secretsDir, '/');
        $resolvedEntitlementDir = $entitlementSecretsDir ?? ($baseDir !== '' ? $baseDir.'/entitlements' : '');
        $resolvedWireDir = $wireSecretsDir ?? ($baseDir !== '' ? $baseDir.'/wire' : '');
        $runtime = $app->bound(RuntimeOptions::class) ? $app->make(RuntimeOptions::class) : null;
        $resolvedCells = $cells ?? $runtime->cells ?? array_values(array_unique([$cell, ...array_keys($peers)]));
        if ($resolvedCells === []) {
            throw new RuntimeException('At least one runtime cell is required.');
        }

        $resolvedControlPlane = $controlPlaneCell ?? $runtime->controlPlaneCell ?? $resolvedCells[0];
        $normalizedRoleMap = $roleToCellMap ?? $runtime->roleToCellMap ?? [];
        $headers = new WireHeaderConfig(
            $wirePrefix ?? 'Chassis',
            $cell,
            $resolvedCells,
            $resolvedControlPlane,
            signatureSuffix: $wireSignatureSuffix,
            scopeIdClaim: $scopeIdClaim,
            scopeModeClaim: $scopeModeClaim,
        );
        $wireSecrets = new FileSecrets($resolvedWireDir);

        if ($normalizedRoleMap !== []) {
            $app->singletonIf(
                OutboxRoleMap::class,
                static fn (): OutboxRoleMap => new OutboxRoleMap($normalizedRoleMap),
            );
        }

        if (! $app->bound(TariffGatePort::class)) {
            $app->scoped(
                TariffGatePort::class,
                static fn (Application $container): RedisSignedEntitlementGate => new RedisSignedEntitlementGate(
                    $container->make('redis'),
                    $container->make(ConnectionHygiene::class),
                    $resolvedEntitlementDir,
                    $allowedKeyIds,
                    $entitlementRedisConnection,
                    new JcsCanonicalizer,
                    $entitlementSignaturePrefix,
                    $allowedEntitlementKeys,
                    $uncachedEntitlementKeys,
                ),
            );
        }

        $app->singletonIf(
            CellProcessScope::class,
            static fn (): CellProcessScope => new CellProcessScope(
                $gucPrefix,
                $searchPath,
                $scopeGucNoun,
                $envPrefix,
                $scopeDeniedErrorCode,
                $assertScopeBound,
            ),
        );

        $app->singletonIf(PgAccessEpochFence::class, static fn (): PgAccessEpochFence => new PgAccessEpochFence);
        $app->singletonIf(WireHeaderConfig::class, static fn (): WireHeaderConfig => $headers);

        $app->singletonIf(MountedWireIdentity::class, static fn (): MountedWireIdentity => new MountedWireIdentity($headers, $wireSecrets));
        $app->bindIf(WireTransportInterface::class, static fn (): CurlWireTransport => new CurlWireTransport($peers));
        $app->bindIf(
            WireClient::class,
            static fn (Application $container): WireClient => new WireClient(
                new WireProtocol($headers, new MountedWireKeys($wireSecrets)),
                $container->make(WireTransportInterface::class),
                $container->make(DatabaseManager::class)->getConnections(...),
            ),
        );

        $app->scopedIf(WireBusTransport::class, static fn (Application $container): WireBusTransport => new WireBusTransport(
            $container->make(WireClient::class),
            $headers,
            static function (ExecutionContext $execution, string $peer) use ($container): WireContext {
                if (! $container->bound(ScopeContext::class)) {
                    throw new RuntimeException('A scoped cell identity is required to call Wire.');
                }

                return $container->make(MountedWireIdentity::class)->forScope($container->make(ScopeContext::class), $peer);
            },
        ));
    }

    public static function workerScope(Application $app, string $account, ?string $scopeId): ScopeContext
    {
        if ($scopeId === null || ! UuidV7::isValid($scopeId)) {
            throw new RuntimeException('A cell worker job requires an explicit verified scope.');
        }

        $scope = $app->make(CellProcessScope::class)->resolve($scopeId);
        if ($scope->accountId !== $account) {
            throw new RuntimeException('A cell worker job is outside the worker account.');
        }

        return $scope;
    }
}
