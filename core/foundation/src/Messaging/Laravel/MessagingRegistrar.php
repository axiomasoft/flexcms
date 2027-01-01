<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Laravel;

use Flex\Foundation\Config\Data\CoreOptions;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Messaging\Contracts\BrokerReceiver;
use Flex\Foundation\Messaging\Contracts\CloudEventCodec;
use Flex\Foundation\Messaging\Contracts\DurableMessagePublisher;
use Flex\Foundation\Messaging\Contracts\Inbox;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
use Flex\Foundation\Messaging\Contracts\Outbox;
use Flex\Foundation\Messaging\Contracts\OutboxHealthReader;
use Flex\Foundation\Messaging\Contracts\OutboxRelay;
use Flex\Foundation\Messaging\Contracts\PubSub;
use Flex\Foundation\Messaging\Contracts\TraceContextBridge;
use Flex\Foundation\Messaging\Contracts\WorkerRuntime;
use Flex\Foundation\Messaging\Data\EventConsumerDescriptor;
use Flex\Foundation\Messaging\Enums\PubSubDriver;
use Flex\Foundation\Messaging\EventConsumerRegistry;
use Flex\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use Flex\Foundation\Messaging\Internal\DatabasePollPubSub;
use Flex\Foundation\Messaging\Internal\DefaultWorkerRuntime;
use Flex\Foundation\Messaging\Internal\DistributedBrokerPublisherConsumer;
use Flex\Foundation\Messaging\Internal\DurableBrokerReceiver;
use Flex\Foundation\Messaging\Internal\JsonCloudEventCodec;
use Flex\Foundation\Messaging\Internal\NullPubSub;
use Flex\Foundation\Messaging\Internal\NullTraceContextBridge;
use Flex\Foundation\Messaging\Internal\RedisPubSub;
use Flex\Foundation\Messaging\Internal\SqlDeliveryHealth;
use Flex\Foundation\Messaging\Internal\SqlInbox;
use Flex\Foundation\Messaging\Internal\SqlOutbox;
use Flex\Foundation\Messaging\Internal\SqlOutboxHealthReader;
use Flex\Foundation\Messaging\Internal\SqlOutboxRelay;
use Flex\Foundation\Messaging\OutboxEventProcessor;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Writer\PartitionedPgOutboxDriver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\ApplicationLocator;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MessagingRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(
            ClassicOutboxDriver::class,
            static function (Application $app): ClassicOutboxDriver {
                $maxAttempts = $app->bound(CoreOptions::class)
                    ? max(1, $app->make(CoreOptions::class)->messagingMaxAttempts)
                    : ClassicOutboxDriver::MAX_ATTEMPTS;

                return new ClassicOutboxDriver(maxAttempts: $maxAttempts);
            },
        );
        $app->singletonIf(
            EventPublisherInterface::class,
            static fn (Application $app): EventPublisherInterface => match ($app->make(RuntimeTopology::class)) {
                RuntimeTopology::Classic, RuntimeTopology::ModularBox => $app->make(ClassicOutboxDriver::class),
                RuntimeTopology::Distributed => $app->make(PartitionedPgOutboxDriver::class),
            },
        );
        $app->singletonIf(
            ClassicOutboxDispatcher::class,
            static fn (Application $app): ClassicOutboxDispatcher => new ClassicOutboxDispatcher(
                driver: $app->make(ClassicOutboxDriver::class),
            ),
        );
        $app->singletonIf(
            EventConsumerRegistry::class,
            static fn (Application $app): EventConsumerRegistry => new EventConsumerRegistry(
                compiledStore: $app->make(CompiledRegistryStore::class),
                discoverer: $app->make(ModuleDiscoverer::class),
            ),
        );
        $app->afterResolving(EventConsumerRegistry::class, static function (EventConsumerRegistry $registry, Application $app): void {
            if ($app->bound(DurableMessagePublisher::class)) {
                $registry->register(new EventConsumerDescriptor(
                    module: 'flexcms/foundation',
                    consumer: DistributedBrokerPublisherConsumer::CONSUMER_NAME,
                    event: '*',
                    version: 0,
                    handler: DistributedBrokerPublisherConsumer::class,
                ));
            }
        });
        $app->singletonIf(
            OutboxEventProcessor::class,
            static fn (Application $app): OutboxEventProcessor => new OutboxEventProcessor(
                dispatcher: $app->make(ClassicOutboxDispatcher::class),
                consumers: $app->make(EventConsumerRegistry::class),
                contextRunner: $app->make(ExecutionContextRunner::class),
                installation: $app->make(ConfiguredInstallation::class),
                scopeCodec: $app->make(DataScopeCodec::class),
                container: $app,
                moduleStates: $app->make(ModuleStateStore::class),
            ),
        );
        $app->singletonIf(
            OutboxHealthReader::class,
            static fn (Application $app): OutboxHealthReader => new SqlOutboxHealthReader(
                connections: $app->bound(ConnectionResolverInterface::class)
                    ? $app->make(ConnectionResolverInterface::class)
                    : ($app->bound('db') ? $app->make('db') : null),
            ),
        );
        $app->singleton(
            MessageContractRegistry::class,
            static fn (): ArrayMessageContractRegistry => new ArrayMessageContractRegistry(contracts: []),
        );
        $app->scoped(BrokerReceiver::class, static fn (): DurableBrokerReceiver => new DurableBrokerReceiver(ApplicationLocator::current(...)));
        $app->scoped(CloudEventCodec::class, static fn (Application $app): JsonCloudEventCodec => new JsonCloudEventCodec(
            scopes: $app->make(DataScopeCodec::class),
            contracts: $app->make(MessageContractRegistry::class),
        ));
        $app->instance(TraceContextBridge::class, new NullTraceContextBridge);
        $app->scoped(
            Outbox::class,
            static fn (Application $app): SqlOutbox => new SqlOutbox(
                current: $app->make(CurrentWorkScope::class),
                issuer: $app->make(StoredWorkIssuer::class),
                contracts: $app->make(MessageContractRegistry::class),
                scopes: $app->make(DataScopeCodec::class),
                traces: $app->make(TraceContextBridge::class),
                publisher: $app->make(EventPublisherInterface::class),
            ),
        );
        $app->scoped(
            OutboxRelay::class,
            static fn (Application $app): SqlOutboxRelay => new SqlOutboxRelay(
                current: $app->make(CurrentWorkScope::class),
                scopes: $app->make(DataScopeCodec::class),
                connection: $app->make(Connection::class),
                clock: $app->make(ClockInterface::class),
                leaseSeconds: $app->make(CoreOptions::class)->messagingLeaseSeconds,
                maxAttempts: $app->make(CoreOptions::class)->messagingMaxAttempts,
                backoffCapSeconds: $app->make(CoreOptions::class)->messagingBackoffCapSeconds,
            ),
        );
        $app->scoped(
            Inbox::class,
            static fn (Application $app): SqlInbox => new SqlInbox(
                current: $app->make(CurrentWorkScope::class),
                contracts: $app->make(MessageContractRegistry::class),
                clock: $app->make(ClockInterface::class),
                table: ClassicOutboxSchema::RECEIPTS_TABLE,
            ),
        );
        $app->scoped(
            SqlDeliveryHealth::class,
            static fn (Application $app): SqlDeliveryHealth => new SqlDeliveryHealth(
                connection: $app->make(ConnectionInterface::class),
                clock: $app->make(ClockInterface::class),
                table: ClassicOutboxSchema::EVENTS_TABLE,
            ),
        );
        $app->singleton(PubSub::class, static fn (Application $app): PubSub => $app->make(match ($app->make(CoreOptions::class)->pubsubDriver) {
            PubSubDriver::Redis => RedisPubSub::class,
            PubSubDriver::Database => DatabasePollPubSub::class,
            PubSubDriver::Null => NullPubSub::class,
        }));
        $app->singleton(WorkerRuntime::class, static fn (): DefaultWorkerRuntime => new DefaultWorkerRuntime(ApplicationLocator::current(...)));
    }

    #[Override]
    public function boot(Application $app): void {}
}
