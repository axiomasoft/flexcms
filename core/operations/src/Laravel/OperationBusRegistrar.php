<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Laravel;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Operations\Bus\BusInTransactionGuard;
use FlexCMS\Operations\Bus\CompiledTopologyRouteResolver;
use FlexCMS\Operations\Bus\LocalBusTransport;
use FlexCMS\Operations\Bus\OperationBusInvokerAdapter;
use FlexCMS\Operations\Bus\OperationRouteResolver;
use FlexCMS\Operations\Bus\WireBusTransport;
use FlexCMS\Operations\Invocation\Contracts\OperationInputAdmission;
use FlexCMS\Operations\Invocation\Contracts\OperationInvoker;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\OperationBus;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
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
            static function (Application $app): BusInTransactionGuard {
                $topology = 'classic';
                if ($app->bound('config')) {
                    $configured = $app->make('config')->get('topology.mode', 'classic');
                    if (is_string($configured) && $configured !== '') {
                        $topology = $configured;
                    }
                }

                return new BusInTransactionGuard(
                    activeConnections: static fn (): array => $app->bound('db')
                        ? array_values($app->make(DatabaseManager::class)->getConnections())
                        : [],
                    topology: $topology,
                );
            },
        );

        $app->singletonIf(
            OperationBus::class,
            static function (Application $app): OperationBus {
                $invoker = $app->make(OperationInvoker::class);
                if ($invoker instanceof OperationBusInvokerAdapter) {
                    return $invoker->bus();
                }

                return self::buildBus($app, $invoker);
            },
        );

        $app->extend(OperationInvoker::class, static function (OperationInvoker $inner, Application $app): OperationInvoker {
            if ($inner instanceof OperationBusInvokerAdapter) {
                return $inner;
            }

            if ($app->resolved(OperationBus::class)) {
                $bus = $app->make(OperationBus::class);
            } else {
                $bus = self::buildBus($app, $inner);
                $app->instance(OperationBus::class, $bus);
            }

            return self::buildAdapter($app, $bus, $inner);
        });
    }

    #[Override]
    public function boot(Application $app): void {}

    private static function buildBus(Application $app, OperationInvoker $inner): OperationBus
    {
        $wireTransport = $app->bound(WireBusTransport::class)
            ? $app->make(WireBusTransport::class)
            : ($app->bound(WireClient::class) && $app->bound(WireHeaderConfig::class)
                ? new WireBusTransport($app->make(WireClient::class), $app->make(WireHeaderConfig::class))
                : null);

        return new OperationBus(
            routes: $app->make(OperationRouteResolver::class),
            localTransport: new LocalBusTransport($inner),
            wireTransport: $wireTransport,
            transactionGuard: $app->make(BusInTransactionGuard::class),
        );
    }

    private static function buildAdapter(Application $app, OperationBus $bus, OperationInvoker $inner): OperationBusInvokerAdapter
    {
        return new OperationBusInvokerAdapter(
            bus: $bus,
            inputAdmission: $inner instanceof OperationInputAdmission ? $inner : null,
            contextResolver: static function (OperationInvocation $invocation) use ($app): ExecutionContext {
                if ($app->bound(ExecutionContext::class)) {
                    return $app->make(ExecutionContext::class);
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
