<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Laravel;

use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\StoredWorkIssuer;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Messaging\Contracts\BrokerReceiver;
use FlexCMS\Foundation\Messaging\Contracts\CloudEventCodec;
use FlexCMS\Foundation\Messaging\Contracts\Inbox;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use FlexCMS\Foundation\Messaging\Contracts\Outbox;
use FlexCMS\Foundation\Messaging\Contracts\OutboxRelay;
use FlexCMS\Foundation\Messaging\Contracts\PubSub;
use FlexCMS\Foundation\Messaging\Contracts\TraceContextBridge;
use FlexCMS\Foundation\Messaging\Contracts\WorkerRuntime;
use FlexCMS\Foundation\Messaging\Enums\PubSubDriver;
use FlexCMS\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use FlexCMS\Foundation\Messaging\Internal\DatabasePollPubSub;
use FlexCMS\Foundation\Messaging\Internal\DefaultWorkerRuntime;
use FlexCMS\Foundation\Messaging\Internal\DurableBrokerReceiver;
use FlexCMS\Foundation\Messaging\Internal\JsonCloudEventCodec;
use FlexCMS\Foundation\Messaging\Internal\NullPubSub;
use FlexCMS\Foundation\Messaging\Internal\NullTraceContextBridge;
use FlexCMS\Foundation\Messaging\Internal\RedisPubSub;
use FlexCMS\Foundation\Messaging\Internal\SqlDeliveryHealth;
use FlexCMS\Foundation\Messaging\Internal\SqlInbox;
use FlexCMS\Foundation\Messaging\Internal\SqlOutbox;
use FlexCMS\Foundation\Messaging\Internal\SqlOutboxRelay;
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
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
            EventPublisherInterface::class,
            static fn (): EventPublisherInterface => new ClassicOutboxDriver,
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
                scopes: $app->make(DataScopeCodec::class),
                current: $app->make(CurrentWorkScope::class),
                issuer: $app->make(StoredWorkIssuer::class),
                contracts: $app->make(MessageContractRegistry::class),
                clock: $app->make(ClockInterface::class),
                traces: $app->make(TraceContextBridge::class),
                table: ClassicOutboxSchema::EVENTS_TABLE,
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
