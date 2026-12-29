<?php

declare(strict_types=1);

namespace CoreX\Chat\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface ChatGateway
{
    public function space(SpaceId $space): SpaceView;

    /**
     * @param  list<ActorRef>  $members
     * @param  array<string, scalar|null>  $extraData
     */
    public function openChannel(
        SpaceId $space,
        string $name,
        string $title,
        ActorRef $createdBy,
        string $type = 'support',
        array $members = [],
        array $extraData = [],
    ): ChannelView;

    public function channel(SpaceId $space, ChannelId $channel): ChannelView;

    /** @return Page<ChannelView> */
    public function listChannels(
        SpaceId $space,
        ActorRef $viewer,
        ?string $type = null,
        ?string $cursor = null,
        int $limit = 50,
    ): Page;

    public function sendText(
        SpaceId $space,
        ChannelId $channel,
        ActorRef $sender,
        string $body,
        ?string $clientMessageId = null,
        ?MessageId $replyTo = null,
    ): SendMessageResult;

    /** @return Page<MessageView> */
    public function history(
        SpaceId $space,
        ChannelId $channel,
        ?string $cursor = null,
        int $limit = 50,
    ): Page;
}
