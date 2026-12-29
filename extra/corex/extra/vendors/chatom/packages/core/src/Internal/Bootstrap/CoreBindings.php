<?php

declare(strict_types=1);

namespace Chatom\Internal\Bootstrap;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Internal\Providers\EloquentUserProvider;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Agents\Contracts\AgentReplyPruner;
use Chatom\Agents\Internal\Services\AgentReplyRetentionPruner;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Internal\CoreAuditIntents;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Audit\Internal\Services\AuditIdFactory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Internal\Services\LockedMessageAccess;
use Chatom\Authorization\Internal\Services\MemberAuthorizer;
use Chatom\Authorization\Internal\Services\ReadChannelAccess;
use Chatom\Authorization\Internal\Services\ResolvingChannelPolicies;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\RegistryCapabilities;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Persistence\EloquentChannelRepository;
use Chatom\Channels\Internal\Reads\SqlChannelListing;
use Chatom\Channels\Internal\Reads\SqlChannelSnapshots;
use Chatom\Channels\Internal\Services\ChannelsApi;
use Chatom\ChatManager;
use Chatom\Chatom;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Configuration\Internal\Settings\HttpSettings;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Configuration\Internal\Settings\TenancySettings;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentsApi;
use Chatom\Documents\Testing\NodeRegistryView;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Internal\ContainerEventEnvelopeFactory;
use Chatom\Events\Internal\IntegrationEventRecorder;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Internal\Services\MembersApi;
use Chatom\Mentions\Contracts\Mentions;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Internal\Persistence\EloquentMentionRepository;
use Chatom\Mentions\Internal\Services\MentionsApi;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Contracts\MessagePurge;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Internal\Persistence\EloquentMessageRepository;
use Chatom\Messages\Internal\Persistence\EloquentRecoveryReader;
use Chatom\Messages\Internal\Reads\SnapshotViewerProjection;
use Chatom\Messages\Internal\Reads\SqlMessageListing;
use Chatom\Messages\Internal\Reads\SqlMessageSnapshots;
use Chatom\Messages\Internal\Reads\SqlStreamAggregates;
use Chatom\Messages\Internal\Reads\SqlViewerMessages;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Internal\Reads\TransactionEventsServiceProvider;
use Chatom\Messages\Internal\Reads\TransactionReadLocks;
use Chatom\Messages\Internal\Services\MessagePurgeService;
use Chatom\Messages\Internal\Services\MessagesApi;
use Chatom\Messages\Internal\Services\OperationMessageTransitions;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Messages\Internal\Views\FilelessMessages;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Internal\Bootstrap\OperationBindings;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Persistence\ConnectionIdempotencyReceiptStore;
use Chatom\Operations\Internal\ReceiptChannelReads;
use Chatom\Operations\Internal\Services\PipelineOperations;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\CoreDeliveryWriter;
use Chatom\Outbox\Internal\CoreOutboxWriter;
use Chatom\Outbox\Internal\RelayHeartbeat;
use Chatom\Outbox\OutboxWriter;
use Chatom\Pins\Contracts\Pins;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Persistence\EloquentPinRepository;
use Chatom\Pins\Internal\Services\PinsApi;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Persistence\EloquentReactionRepository;
use Chatom\Reactions\Internal\Services\ReactionsApi;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Internal\Services\ReadStateApi;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Internal\DefaultChannelNamer;
use Chatom\Realtime\Internal\Services\RealtimeApi;
use Chatom\Repair\Internal\Bootstrap\RepairBindings;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Internal\Bootstrap\SchemaBootstrap;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\CompiledSchemaSpaceResolver;
use Chatom\Search\Internal\CoreSearchProjectionWriter;
use Chatom\Search\Internal\SqlSearchProjectionSource;
use Chatom\Search\SearchProjectionSource;
use Chatom\Search\SearchProjectionWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\Services\ConnectionSpaceTransactions;
use Chatom\Spaces\Internal\Services\RegistrySpaceDefinitions;
use Chatom\Spaces\Internal\Services\SpacesApi;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Testing\SpaceRegistryView;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Support\Contracts\ScopedCursorCodec;
use Chatom\Support\Internal\HmacScopedCursorCodec;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Packman\Attributes\Internal;
use WeakMap;

/**
 * Explicit composition root for register(). No reflection discovery and no work inside the closures.
 */
#[Internal]
final class CoreBindings
{
    public static function register(Application $app): void
    {
        $app->bind(DefinitionsLoader::class);

        $app->scoped(ActorDirectory::class, static function (Application $app): ActorDirectory {
            $settings = $app->make(ActorSettings::class);
            $classes = $settings->providers;

            if ($classes === [] && $settings->includeDefaultUserProvider) {
                $classes = [EloquentUserProvider::class];
            }

            $providers = array_map(
                static function (mixed $class) use ($app): ActorProvider {
                    $provider = $app->make($class);

                    if (! $provider instanceof ActorProvider) {
                        throw InvalidConfigurationException::forMessage(
                            "Actor provider [{$class}] must implement ActorProvider.",
                        );
                    }

                    return $provider;
                },
                $classes,
            );

            if ($settings->includeDefaultUserProvider
                && ! array_any($providers, static fn (ActorProvider $provider): bool => $provider->type() === ActorRef::USER)) {
                $providers[] = $app->make(EloquentUserProvider::class);
            }

            return new ActorRegistry($providers);
        });

        $app->singleton(
            RuntimeDefinitions::class,
            static fn (Application $app): RuntimeDefinitions => $app->make(DefinitionsLoader::class)->load(),
        );

        $app->bind(GraphView::class, static fn (Application $app): GraphView => $app->make(RuntimeDefinitions::class)->plugins);
        $app->bind(NodeRegistryView::class, static fn (Application $app): NodeRegistryView => $app->make(NodeRegistry::class));
        $app->bind(SpaceRegistryView::class, static fn (Application $app): SpaceRegistryView => $app->make(SpaceRegistry::class));

        SchemaBootstrap::register($app);

        $app->bind(
            SpaceRegistry::class,
            static fn (Application $app): SpaceRegistry => $app->make(RuntimeDefinitions::class)->spaces,
        );
        $app->bind(SchemaSpaceResolver::class, CompiledSchemaSpaceResolver::class);
        $app->bind(
            SpaceDefinitions::class,
            static fn (Application $app): SpaceDefinitions => new RegistrySpaceDefinitions($app),
        );
        $app->bind(
            SpaceTransactions::class,
            static fn (Application $app): SpaceTransactions => new ConnectionSpaceTransactions(
                $app->make(SpaceDefinitions::class),
                $app->make(DatabaseManager::class),
            ),
        );
        $app->alias(SpaceTransactions::class, OperationTransactions::class);
        OperationBindings::register($app);

        $app->bind(
            RejectionReasons::class,
            static fn (Application $app): RejectionReasons => new RejectionReasons($app->make(RuntimeDefinitions::class)->plugins->order),
        );

        // Driver factories and resolved instances belong to the current request or job.
        $app->scoped(
            ChatManager::class,
            static fn (Application $app): ChatManager => new ChatManager(drivers: $app->make(DriverSettings::class), container: $app),
        );

        $app->bind(
            CapabilityRegistry::class,
            static fn (Application $app): CapabilityRegistry => $app->make(RuntimeDefinitions::class)->capabilities,
        );
        $app->bind(static function (Application $app): Capabilities {
            /** @var WeakMap<RuntimeDefinitions, Capabilities> $registries */
            static $registries = new WeakMap;
            $definitions = $app->make(RuntimeDefinitions::class);

            return $registries[$definitions] ??= new RegistryCapabilities($definitions->capabilities);
        });
        $app->bind(Authorizer::class, MemberAuthorizer::class);
        $app->bind(ChannelPolicies::class, ResolvingChannelPolicies::class);
        $app->bind(MessageSnapshotReader::class, SqlMessageSnapshots::class);
        $app->bind(ChannelSnapshotReader::class, SqlChannelSnapshots::class);
        $app->bind(ScopedCursorCodec::class, HmacScopedCursorCodec::class);
        $app->bind(ChannelListingScope::class, SqlChannelListing::class);
        $app->bind(ChannelAccess::class, ReadChannelAccess::class);
        $app->bind(MessageAccess::class, LockedMessageAccess::class);
        $app->bind(MessageListingScope::class, SqlMessageListing::class);
        $app->bind(ViewerMessageReader::class, SqlViewerMessages::class);
        $app->bind(MessageViewerProjection::class, SnapshotViewerProjection::class);
        $app->bind(MessageReadLocks::class, TransactionReadLocks::class);
        $app->scoped(MessageStreamAggregates::class, SqlStreamAggregates::class);
        $app->scoped(RelayHeartbeat::class);
        $app->register(TransactionEventsServiceProvider::class);
        $app->singleton(TransactionEpochs::class);
        $app->scoped(ReceiptChannelReads::class);
        $app->scoped(OperationHandles::class);
        $app->bind(MessageTransitions::class, OperationMessageTransitions::class);

        // Stateless resolver obtains immutable settings from the current definitions.
        $app->bind(static function (Application $app): EventFamilyRegistry {
            /** @var WeakMap<RuntimeDefinitions, EventFamilyRegistry> $registries */
            static $registries = new WeakMap;
            $definitions = $app->make(RuntimeDefinitions::class);

            return $registries[$definitions] ??= new EventFamilyRegistry([
                ...EventFamilyRegistry::withDefaults()->all(),
                ...$definitions->plugins->eventFamilies,
            ]);
        });
        $app->scoped(EventEnvelopeFactory::class, ContainerEventEnvelopeFactory::class);
        $app->scoped(IntegrationEvents::class, IntegrationEventRecorder::class);
        $app->bind(PluginContributions::class, static fn (Application $app): PluginContributions => new PluginContributions($app));
        $app->bind(MediaProbes::class, static fn (Application $app): MediaProbes => $app->make(PluginContributions::class)->mediaProbes());
        $app->singleton(FilelessMessages::class);
        $app->bind(MediaProbe::class, static fn (Application $app): MediaProbe => $app->make(MediaProbes::class));
        // One registry per definitions snapshot, like every settings object: resetting the snapshot resets it.
        $app->bind(static function (Application $app): NodeRegistry {
            /** @var WeakMap<RuntimeDefinitions, NodeRegistry> $registries */
            static $registries = new WeakMap;
            $definitions = $app->make(RuntimeDefinitions::class);

            return $registries[$definitions] ??= NodeRegistry::fromGraph($definitions->plugins);
        });
        $app->bind(Operations::class, PipelineOperations::class);

        // Read/store repositories (the swap seam for a non-Eloquent store at
        // extreme scale): the default space-aware Eloquent implementations.
        $app->bind(MessageRepository::class, EloquentMessageRepository::class);
        $app->bind(ChannelRepository::class, EloquentChannelRepository::class);
        $app->bind(ReactionRepository::class, EloquentReactionRepository::class);
        $app->bind(PinRepository::class, EloquentPinRepository::class);
        $app->bind(MentionRepository::class, EloquentMentionRepository::class);
        $app->bind(OutboxWriter::class, CoreOutboxWriter::class);
        $app->bind(OutboundEventSink::class, OutboxWriter::class);
        $app->bind(IdempotencyReceiptStore::class, ConnectionIdempotencyReceiptStore::class);
        $app->bind(RecoveryReader::class, EloquentRecoveryReader::class);

        $app->bind(Spaces::class, SpacesApi::class);
        $app->bind(Channels::class, ChannelsApi::class);
        $app->bind(Members::class, MembersApi::class);
        $app->bind(MessagePurge::class, MessagePurgeService::class);
        $app->bind(AgentReplyPruner::class, AgentReplyRetentionPruner::class);
        $app->bind(Messages::class, MessagesApi::class);
        $app->bind(Reactions::class, ReactionsApi::class);
        $app->bind(Pins::class, PinsApi::class);
        $app->bind(Mentions::class, MentionsApi::class);
        $app->bind(ReadState::class, ReadStateApi::class);
        $app->bind(Documents::class, DocumentsApi::class);
        $app->bind(Realtime::class, RealtimeApi::class);

        $app->singleton(
            static function (Application $app): SignalRecorder {
                $class = $app->make(OperationRecorders::class)->signalRecorder;

                return Values::makeAs($app, $class, SignalRecorder::class);
            },
        );
        $app->singleton(
            static function (Application $app): IdempotentAuditSink {
                $class = $app->make(OperationRecorders::class)->auditRecorder;

                return Values::makeAs($app, $class, IdempotentAuditSink::class);
            },
        );
        $app->when(DatabaseAuditRecorder::class)
            ->needs(ConnectionInterface::class)
            ->give(static fn (): ?ConnectionInterface => null);
        $app->when(DatabaseAuditRecorder::class)->needs('$table')
            ->give(static fn (Application $app): string => ($app->make(CompiledSchema::class)->space('default') ?? throw new LogicException('Missing default schema space.'))->table('audit_records'));
        $app->singleton(Signals::class);
        // Audit producers capture the current tenant context; resolve them anew for each consumer.
        $app->bind(DeliveryWriter::class, CoreDeliveryWriter::class);
        $app->bind(SearchProjectionSource::class, SqlSearchProjectionSource::class);
        $app->bind(SearchProjectionWriter::class, CoreSearchProjectionWriter::class);
        $app->bind(AuditIntents::class, CoreAuditIntents::class);
        $app->bind(AuditIds::class, AuditIdFactory::class);

        // PresenceStore / PushDriver are resolved through the ChatManager driver
        // registry; bind the contracts to the configured driver so pipes and
        // services can depend on the contract directly.
        $app->bind(
            PresenceStore::class,
            static fn (Application $app): PresenceStore => $app->make(ChatManager::class)->presenceStore(),
        );

        $app->bind(
            PushDriver::class,
            static fn (Application $app): PushDriver => $app->make(ChatManager::class)->pushDriver(),
        );

        // Realtime channel names: broadcast drivers publish on them, hosts authorize them; a host may rebind the namer.
        $app->bind(ChannelNamer::class, DefaultChannelNamer::class);

        // Tenancy-neutral seams: the host's tenancy library and the HTTP space choice, both config-cache safe class-strings.
        // Not shared: current() is asked on every use, never kept between requests or jobs.
        $app->bind(
            TenantContext::class,
            static fn (Application $app): TenantContext => Values::makeAs($app, $app->make(TenancySettings::class)->context, TenantContext::class),
        );
        $app->bind(
            SpaceSelector::class,
            static fn (Application $app): SpaceSelector => Values::makeAs($app, $app->make(HttpSettings::class)->spaceSelector, SpaceSelector::class),
        );

        // The public facade owns services that capture scoped drivers, so it must
        // be rebuilt alongside them for each request or daemon job.
        $app->scoped(Chatom::class);
        $app->alias(Chatom::class, 'chatom');

        RepairBindings::register($app);
    }
}
