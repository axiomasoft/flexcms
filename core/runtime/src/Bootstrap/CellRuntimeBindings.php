<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Bootstrap;

use Closure;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\Entitlements\RedisSignedEntitlementGate;
use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Runtime\Tenancy\CellProcessScope;
use FlexCMS\Runtime\Wire\MountedWireKeys;
use FlexCMS\Wire\Client\CurlWireTransport;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Server\PgAccessEpochFence;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\WireProtocol;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final class CellRuntimeBindings
{
    private const string CONFIG_BINDING = self::class.'@config';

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
        $configRepo = $app->bound('config') ? $app->make('config') : null;
        $configuredCells = ($configRepo !== null && is_array($configRepo->get('runtime.cells'))) ? $configRepo->get('runtime.cells') : null;
        $configuredControlPlane = ($configRepo !== null && is_string($configRepo->get('runtime.control_plane_cell')) && $configRepo->get('runtime.control_plane_cell') !== '')
            ? $configRepo->get('runtime.control_plane_cell')
            : null;
        $configuredRoleMap = ($configRepo !== null && is_array($configRepo->get('runtime.role_to_cell_map'))) ? $configRepo->get('runtime.role_to_cell_map') : null;

        /** @var list<string> $resolvedCells */
        $resolvedCells = [];
        $cellSource = $cells ?? ($configuredCells !== null && $configuredCells !== [] ? array_values($configuredCells) : array_values(array_unique([$cell, ...array_keys($peers)])));
        foreach ($cellSource as $item) {
            if (is_string($item) && $item !== '') {
                $resolvedCells[] = $item;
            }
        }
        if ($resolvedCells === []) {
            $resolvedCells = [$cell];
        }
        $resolvedControlPlane = $controlPlaneCell ?? $configuredControlPlane ?? $resolvedCells[0];

        /** @var array<string, string> $normalizedRoleMap */
        $normalizedRoleMap = [];
        $rawRoleMap = $roleToCellMap ?? $configuredRoleMap;
        if (is_array($rawRoleMap)) {
            foreach ($rawRoleMap as $roleKey => $targetCell) {
                if (is_string($roleKey) && $roleKey !== '' && is_string($targetCell) && $targetCell !== '') {
                    $normalizedRoleMap[$roleKey] = $targetCell;
                }
            }
        }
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

        $app->instance(self::CONFIG_BINDING, [
            'headers' => $headers,
            'wireSecrets' => $wireSecrets,
            'roleToCellMap' => $normalizedRoleMap !== [] ? $normalizedRoleMap : null,
        ]);

        if ($normalizedRoleMap !== [] && class_exists(OutboxRoleMap::class)) {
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

        $app->bindIf(
            WireClient::class,
            static fn (Application $container): WireClient => new WireClient(
                new WireProtocol($headers, new MountedWireKeys($wireSecrets)),
                new CurlWireTransport($peers),
                $container->make(DatabaseManager::class)->getConnections(...),
            ),
        );
    }

    public static function workerScope(Application $app, string $account, ?string $scopeId): ScopeContext
    {
        if (! self::isUuid($scopeId)) {
            throw new RuntimeException('A cell worker job requires an explicit verified scope.');
        }

        $scope = $app->make(CellProcessScope::class)->resolve($scopeId);
        if ($scope->accountId !== $account) {
            throw new RuntimeException('A cell worker job is outside the worker account.');
        }

        return $scope;
    }

    public static function wireIdentity(Application $app, ScopeContext $scope, string $peer): WireContext
    {
        if (! self::isUuid($scope->scopeId)) {
            throw new RuntimeException('A scoped cell identity is required to call Wire.');
        }

        $config = self::runtimeConfig($app);
        /** @var WireHeaderConfig $headers */
        $headers = $config['headers'];
        /** @var FileSecrets $wireSecrets */
        $wireSecrets = $config['wireSecrets'];

        $claims = json_decode($wireSecrets->read('worker-'.$scope->scopeId.'.json'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($claims)) {
            throw new RuntimeException('Invalid mounted Wire identity payload.');
        }

        $claims['audience_cell'] = $peer;
        $context = WireContext::fromClaims($claims, $headers);
        if (
            $context->accountId !== $scope->accountId
            || $context->incarnation !== $scope->incarnation
            || $context->scopeId !== $scope->scopeId
            || $context->issuerCell !== $headers->localCell
            || $context->scopeMode->isSystem()
        ) {
            throw new RuntimeException('Mounted Wire identity is outside the job scope.');
        }

        return $context;
    }

    /** @return array{headers: WireHeaderConfig, wireSecrets: FileSecrets} */
    private static function runtimeConfig(Application $app): array
    {
        if (! $app->bound(self::CONFIG_BINDING)) {
            throw new RuntimeException('CellRuntimeBindings must be registered before resolving Wire identity.');
        }

        /** @var array{headers: WireHeaderConfig, wireSecrets: FileSecrets} $config */
        $config = $app->make(self::CONFIG_BINDING);

        return $config;
    }

    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
