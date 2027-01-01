<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Operations\Audit\OperationAuditLogger;
use Flex\Operations\Bus\BoxControlPlane;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Operations\Bus\Internal\ScopedBusHolder;
use Flex\Operations\Bus\LocalBusTransport;
use Flex\Operations\Bus\OperationBusInvokerAdapter;
use Flex\Operations\Bus\OperationRouteResolver;
use Flex\Operations\Bus\WireBusTransport;
use Flex\Operations\Invocation\Contracts\OperationInputAdmission;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Signing\WireHeaderConfig;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Tenant\Enums\IsolationMode;

/**
 * Wires OperationBus and rebinds OperationInvoker onto OperationBusInvokerAdapter
 * so REST and MCP GuardedToolInvoker share identical topology & transaction guards (K04).
 */
#[Spi(kind: SpiKind::Call, since: '2.0')]
final class OperationBusRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(
            OperationRouteResolver::class,
            static fn (Application $app): OperationRouteResolver => CompiledTopologyRouteResolver::fromCacheFile(
                $app->basePath('bootstrap/cache/flex-topology.php'),
            ),
        );

        $app->singletonIf(
            BusInTransactionGuard::class,
            static fn (Application $app): BusInTransactionGuard => new BusInTransactionGuard(
                activeConnections: static fn (): array => $app->bound('db')
                    ? array_values($app->make(DatabaseManager::class)->getConnections())
                    : [],
                topology: $app->make(RuntimeTopology::class),
            ),
        );
        $app->scoped(BoxControlPlane::class, static fn (Application $app): BoxControlPlane => new BoxControlPlane(
            modules: $app->make(ModuleRegistry::class),
            connection: static fn (): ConnectionInterface => $app->make(DatabaseManager::class)->connection(),
            currentScope: static fn (): ?ScopeContext => $app->bound(ScopeContext::class) ? $app->make(ScopeContext::class) : null,
        ));

        $app->scoped(ScopedBusHolder::class);

        if (! $app->bound(OperationBus::class)) {
            $app->scoped(
                OperationBus::class,
                static function (Application $app): OperationBus {
                    $holder = $app->make(ScopedBusHolder::class);
                    if ($holder->bus instanceof OperationBus) {
                        return $holder->bus;
                    }
                    $invoker = self::resolveInvoker($app);
                    if ($invoker instanceof OperationBusInvokerAdapter) {
                        return $invoker->bus();
                    }

                    return $holder->bus = self::buildBus($app, $invoker);
                },
            );
        }

        $app->extend(OperationInvoker::class, static function (OperationInvoker $inner, Application $app): OperationInvoker {
            if ($inner instanceof OperationBusInvokerAdapter) {
                return $inner;
            }

            $holder = $app->make(ScopedBusHolder::class);
            $bus = $holder->bus instanceof OperationBus
                ? $holder->bus
                : ($holder->bus = self::buildBus($app, $inner));

            return self::buildAdapter($app, $bus, $inner);
        });
    }

    #[Override]
    public function boot(Application $app): void {}

    private static function resolveInvoker(Application $app): OperationInvoker
    {
        return $app->make(OperationInvoker::class);
    }

    private static function buildBus(Application $app, OperationInvoker $inner): OperationBus
    {
        $wireTransport = $app->bound(WireBusTransport::class)
            ? $app->make(WireBusTransport::class)
            : ($app->bound(WireClient::class) && $app->bound(WireHeaderConfig::class)
                ? new WireBusTransport($app->make(WireClient::class), $app->make(WireHeaderConfig::class))
                : null);

        $auditLogger = $app->bound(OperationAuditLogger::class)
            ? $app->make(OperationAuditLogger::class)
            : new OperationAuditLogger(static fn (): ?ConnectionInterface => $app->bound('db') ? $app->make(DatabaseManager::class)->connection() : null);

        return new OperationBus(
            routes: $app->make(OperationRouteResolver::class),
            localTransport: new LocalBusTransport(
                $inner,
                $app->make(RuntimeTopology::class) === RuntimeTopology::ModularBox ? $app->make(BoxControlPlane::class) : null,
            ),
            wireTransport: $wireTransport,
            transactionGuard: $app->make(BusInTransactionGuard::class),
            auditLogger: $auditLogger,
        );
    }

    private static function buildAdapter(Application $app, OperationBus $bus, OperationInvoker $inner): OperationBusInvokerAdapter
    {
        return new OperationBusInvokerAdapter(
            bus: $bus,
            inputAdmission: $inner instanceof OperationInputAdmission ? $inner : null,
            contextResolver: static function (OperationInvocation $invocation) use ($app): ExecutionContext {
                if ($app->bound(ExecutionContext::class)) {
                    $bound = $app->make(ExecutionContext::class);
                    if ($invocation->context->metadata()->method !== '' && $bound->channel === 'web') {
                        return new ExecutionContext(
                            installationId: $bound->installationId,
                            tenantId: $bound->tenantId,
                            isolationMode: $bound->isolationMode,
                            scope: $bound->scope,
                            locale: $bound->locale,
                            channel: 'http',
                            restoreEpoch: $bound->restoreEpoch,
                            appId: $bound->appId,
                        );
                    }

                    return $bound;
                }
                $identityId = $invocation->context->tenant()->id();
                if ($identityId === '') {
                    $identityId = '00000000-0000-7000-8000-000000000000';
                }

                return new ExecutionContext(
                    installationId: $identityId,
                    tenantId: $identityId,
                    isolationMode: IsolationMode::Single,
                    scope: new ScopeDimension($identityId, 'tenant', $identityId),
                    locale: 'en',
                    channel: 'operation',
                    restoreEpoch: str_repeat('0', 64),
                    appId: ExecutionContext::defaultAppIdForInstallation($identityId),
                );
            },
        );
    }
}
