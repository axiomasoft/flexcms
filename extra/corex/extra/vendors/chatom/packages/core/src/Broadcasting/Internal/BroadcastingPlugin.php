<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal;

use Chatom\Broadcasting\Internal\Drivers\EchoDriverFactory;
use Chatom\Broadcasting\Internal\Drivers\RedisDriverFactory;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\Broadcasting\Internal\Services\RealtimeOutboxFanout;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginRegistrar as ChatomPluginRegistrar;
use Packman\Attributes\Internal;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/** Durable broadcast consumer and transports; core registers it always, the host picks a driver by name. */
#[Internal]
final readonly class BroadcastingPlugin implements ChatomExtension, ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public const string ID = 'chatom.broadcasting';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, requires: ['chatom.core']);
    }

    public function register(PluginRegistrar $registrar): void {}

    public function contribute(ChatomPluginRegistrar $registrar): void
    {
        $registrar
            ->driver(DriverKind::Broadcast, 'echo', EchoDriverFactory::class)
            ->driver(DriverKind::Broadcast, 'redis', RedisDriverFactory::class)
            ->outboxConsumer(new OutboxConsumerDefinition('realtime', RealtimeOutboxFanout::class));

        foreach (self::stages() as $stage) {
            $registrar->stage($stage);
        }
    }

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            ['slot' => DriverFactory::class, 'id' => 'broadcast.echo', 'implementation' => EchoDriverFactory::class, 'key' => 'broadcast.echo'],
            ['slot' => DriverFactory::class, 'id' => 'broadcast.redis', 'implementation' => RedisDriverFactory::class, 'key' => 'broadcast.redis'],
            ['slot' => OutboxConsumer::class, 'id' => 'realtime', 'implementation' => RealtimeOutboxFanout::class, 'key' => 'realtime'],
        ];
    }

    /** @return list<StageDefinition> */
    public static function stages(): array
    {
        $stages = [
            StageDefinition::make('broadcasting.publish-message-created')->for('message.send')->in(Phase::AfterCommit)
                ->effects(Effects::Dispatch)->before(CoreStages::NOTIFY_OFFLINE)->handledBy(PublishMessageCreated::class),
        ];
        foreach ([
            'message.edit' => 'message-updated', 'message.delete' => 'message-deleted',
            'reaction.add' => 'reaction-added', 'reaction.remove' => 'reaction-removed',
            'node.act' => 'extension-updated', 'member.add' => 'member-added',
            'member.remove' => 'member-removed', 'read.mark' => 'messages-read',
            'member.change-role' => 'member-role-changed',
            'pin.add' => 'pin-added', 'pin.remove' => 'pin-removed',
            'channel.update' => 'channel-updated', 'channel.archive' => 'channel-archived',
            'channel.delete' => 'channel-deleted',
        ] as $operation => $event) {
            $operations = match ($operation) {
                'member.add' => [$operation, 'channel.create', 'channel.open-direct'],
                'channel.archive' => [$operation, 'channel.unarchive'],
                default => [$operation],
            };
            $stages[] = StageDefinition::make('broadcasting.publish-'.$event)->for(...$operations)->in(Phase::AfterCommit)
                ->effects(Effects::Dispatch)->before(CoreStages::DISPATCH_EVENTS)->handledBy(PublishMutation::class);
        }

        return $stages;
    }
}
