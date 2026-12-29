<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;

function recoveryActor(string $id): Actor
{
    return new readonly class($id) implements Actor
    {
        public function __construct(private string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * @param  list<string>  $memberIds
 */
function recoveryChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $memberIds[0],
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
            'revision' => 1,
        ]);
    }

    return $channel;
}

/**
 * @param  array<string, bool>  $capabilities
 */
function recoveryContext(Actor $actor, string $channelId, array $capabilities = []): OperationSnapshot
{
    $connection = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'))->connectionName();

    return new OperationSnapshot(
        operationId: 'recovery.snapshot',
        spaceId: 'default',
        connection: $connection,
        actor: $actor,
        channelId: $channelId,
        capabilities: $capabilities,
    );
}
