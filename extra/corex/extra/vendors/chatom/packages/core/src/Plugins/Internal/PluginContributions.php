<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Internal\Services\PackmanHealthCheckAdapter;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Events\Internal\IntegrationEventFanout;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\Internal\Compilation\ContributionCatalogue;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;

/**
 * The one read path of core consumers to plugin contributions: class names come from the compiled graph of the
 * current RuntimeDefinitions, instances from the container (resolved per call, as tagged services were).
 */
#[Internal]
final readonly class PluginContributions
{
    /** Names of the core fields of a message on the wire: a contributor key or field may not take one. */
    public const array RESERVED_MESSAGE_FIELDS = [
        'id', 'channel_id', 'sender', 'type', 'status', 'content', 'sender_kind', 'nodes', 'body', 'silent', 'reply_to_id',
        'parent_id', 'thread_root_id', 'reaction_summary', 'client_message_id', 'position', 'revision', 'extra_data', 'edited_at',
        'created_at', 'updated_at', 'viewer_state', 'extra',
    ];

    /** The file-source slot owns attachments output; its historical input contributor keeps its key. */
    public const array RESERVED_MESSAGE_OUTPUT_FIELDS = [...self::RESERVED_MESSAGE_FIELDS, 'attachments'];

    public function __construct(private Container $container) {}

    public function graph(): CompiledPluginGraph
    {
        return $this->container->make(RuntimeDefinitions::class)->plugins;
    }

    /** @return list<MessageContributor> */
    public function messageContributors(): array
    {
        return $this->make(array_values(array_filter($this->graph()->messageContributors,
            static fn (string $class): bool => is_a($class, MessageContributor::class, true))), MessageContributor::class);
    }

    /**
     * The fields the contributors add to the views of $messages: one hydrate() call per contributor for the whole page
     * of one space. A field named like a core field of the message wire is a contract violation, never overwritten.
     *
     * @param  list<Message>  $messages
     * @return array<string, array<string, mixed>> message id => contributed fields
     */
    public function hydrateMessages(Space $space, array $messages): array
    {
        if ($messages === []) {
            return [];
        }
        $fields = [];

        $ids = array_fill_keys(array_map(static fn (Message $message): string => Values::string($message->getKey()), $messages), true);
        $snapshots = null;
        $keys = [];
        foreach ($this->graph()->messageContributors as $class) {
            $contributor = $this->container->make($class);

            if (! $contributor instanceof MessageViewContributor) {
                throw new LogicException("Invalid message contributor {$class}.");
            }
            $key = $contributor->key();
            $this->assertIdentity('messageContributors', $class, $key);

            if ($key === '' || isset($keys[$key]) || in_array($key, self::RESERVED_MESSAGE_FIELDS, true)) {
                throw new LogicException("Invalid or duplicate message contributor key {$key}.");
            }
            $keys[$key] = true;

            $snapshots ??= array_map(static fn (Message $message): MessageSnapshot => SnapshotMapper::message($message->getAttributes()), $messages);
            $hydrated = $contributor->hydrate($space->spaceId(), $snapshots);
            foreach ($hydrated as $id => $owned) {
                if (! isset($ids[$id])) {
                    throw new LogicException('Contributor returned a foreign message or invalid field map.');
                }
                $owned = ImmutableJson::object($owned);
                foreach ($owned as $name => $value) {
                    $claim = $this->graph()->identities['messageContributors'][$key] ?? null;

                    if ($claim !== null && ! in_array($name, $claim['fields'], true)) {
                        throw new LogicException("Message contributor {$key} returned undeclared field {$name}.");
                    }

                    if (in_array($name, self::RESERVED_MESSAGE_OUTPUT_FIELDS, true)) {
                        throw new LogicException("Message contributor {$contributor->key()} hydrates the reserved core field {$name}.");
                    }

                    if (array_key_exists($name, $fields[Values::string($id)] ?? [])) {
                        throw new LogicException("Message contributor {$key} collides on field {$name}.");
                    }
                    $fields[Values::string($id)][$name] = $value;
                }
            }
        }

        return $fields;
    }

    /** The registered provider of message files, or null when no plugin provides files. */
    public function messageFileSource(): ?MessageFileSource
    {
        $class = $this->graph()->messageFiles;

        return $class === null ? null : $this->make([$class], MessageFileSource::class)[0] ?? null;
    }

    /** The probes plugins registered, one per MediaKind. */
    public function mediaProbes(): MediaProbes
    {
        return new MediaProbes($this->container, $this->graph()->mediaProbes);
    }

    /** @return list<MessagePurgeMember> Original compiled contribution order. */
    public function purgeSequence(): array
    {
        $members = [];
        foreach ($this->graph()->purgeMembers as $class) {
            $members[] = Values::makeAs($this->container, $class, MessagePurgeMember::class);
        }

        return $members;
    }

    /** @return list<OutboxConsumer> */
    public function outboxConsumers(): array
    {
        $consumers = $this->make($this->graph()->outboxConsumers, OutboxConsumer::class);

        return [new IntegrationEventFanout($this, $this->container->make(DeliveryWriter::class)), ...$consumers];
    }

    /** @return list<RetentionPruner> */
    public function pruners(): array
    {
        return $this->make($this->graph()->pruners, RetentionPruner::class);
    }

    /** @return list<HealthCheck> */
    public function healthChecks(): array
    {
        $instances = [];
        $keys = [];
        $production = $this->container instanceof Application && $this->container->environment('production');

        foreach ($this->graph()->healthChecks as $class) {
            $raw = $this->container->make($class);

            if ($raw instanceof HealthCheck) {
                $instance = $raw;
            } elseif ($raw instanceof PackmanHealthCheck || $raw instanceof DoctorCheck) {
                $instance = new PackmanHealthCheckAdapter($raw, $production);
            } else {
                throw new LogicException("Plugin contribution {$class} does not implement ".HealthCheck::class.'.');
            }

            $key = $instance->code();
            $this->assertIdentity('healthChecks', $class, $key);

            if ($key === '' || isset($keys[$key]) || in_array($key, ContributionCatalogue::CORE_HEALTH, true)) {
                throw new LogicException('PLUGIN_RUNTIME_IDENTITY_DUPLICATE: healthChecks '.$key);
            }
            $keys[$key] = true;
            $instances[] = $instance;
        }

        return $instances;
    }

    /** @return list<ProjectionRebuilder> */
    public function rebuilders(): array
    {
        return $this->make($this->graph()->rebuilders, ProjectionRebuilder::class);
    }

    /** @return list<Command> */
    public function commands(): array
    {
        $commands = $this->make($this->graph()->commands, Command::class);
        $keys = array_fill_keys(ContributionCatalogue::coreCommands(), true);
        foreach ($commands as $command) {
            $name = $command->getName() ?? '';
            $this->graph()->assertMaterializedIdentity('commands', $command::class, $name);
            foreach ([$name, ...$command->getAliases()] as $key) {
                if (! is_string($key) || $key === '' || isset($keys[$key])) {
                    throw new LogicException('COMMAND_KEY_DUPLICATE: '.(is_string($key) ? $key : get_debug_type($key)));
                }
                $keys[$key] = true;
            }
        }

        return $commands;
    }

    /** @return list<string> allowed values of a telemetry label contributed by plugins */
    public function telemetryLabels(string $label): array
    {
        return $this->graph()->telemetryLabels[$label] ?? [];
    }

    /** @return array<string, array{0: string, 1: class-string}> entity key => [table suffix, base model] */
    public function spaceEntities(): array
    {
        return $this->graph()->spaceEntities;
    }

    private function assertIdentity(string $slot, string $class, string $key): void
    {
        foreach ($this->graph()->identities[$slot] ?? [] as $expected => $claim) {
            if ($claim['handler'] === $class && $expected !== $key) {
                throw new LogicException('PLUGIN_RUNTIME_IDENTITY_MISMATCH: '.$slot.' '.$expected.' != '.$key);
            }
        }
    }

    /**
     * @template T of object
     *
     * @param  list<class-string>  $classes
     * @param  class-string<T>  $type
     * @return list<T>
     */
    private function make(array $classes, string $type): array
    {
        $instances = [];
        $keys = [];
        foreach ($classes as $class) {
            $instance = $this->container->make($class);

            if (! $instance instanceof $type) {
                throw new LogicException("Plugin contribution {$class} does not implement {$type}.");
            }
            $slot = match ($type) {
                ProjectionRebuilder::class => 'rebuilders',
                OutboxConsumer::class => 'outboxConsumers',
                default => null,
            };

            if ($slot !== null) {
                $key = match (true) {
                    $slot === 'rebuilders' && $instance instanceof ProjectionRebuilder => $instance->projection()->value,
                    $slot === 'outboxConsumers' && $instance instanceof OutboxConsumer => $instance->key(),
                    default => throw new LogicException('Invalid identity-bearing contribution.'),
                };
                $this->assertIdentity($slot, $class, $key);
                $reserved = match ($slot) {
                    'rebuilders' => array_column(ProjectionCode::cases(), 'value'),
                    'outboxConsumers' => ['core.integration'],
                };

                if ($key === '' || isset($keys[$key]) || in_array($key, $reserved, true)) {
                    throw new LogicException($slot === 'outboxConsumers' ? 'OUTBOX_CONSUMER_KEY_DUPLICATE: '.$key : 'PLUGIN_RUNTIME_IDENTITY_DUPLICATE: '.$slot.' '.$key);
                }
                $keys[$key] = true;
            }
            $instances[] = $instance;
        }

        return $instances;
    }
}
