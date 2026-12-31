<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\SpaceView;
use Chatom\Support\Data\Page;
use DomainException;
use FlexCMS\Chat\Contracts\ChatGateway;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ChatomGateway implements ChatGateway
{
    public function __construct(
        private Spaces $spaces,
        private Channels $channels,
        private Messages $messages,
    ) {}

    public function space(SpaceId $space): SpaceView
    {
        $resolved = $this->spaces->find(new FindSpace($space));

        if (! $resolved->id->equals($space)) {
            throw new DomainException('chat_space_boundary_mismatch');
        }

        return $resolved;
    }

    public function openChannel(
        SpaceId $space,
        string $name,
        string $title,
        ActorRef $createdBy,
        string $type = 'support',
        array $members = [],
        array $extraData = [],
    ): ChannelView {
        $resolvedSpace = $this->space($space);

        $channel = $this->channels->create(new CreateChannel(
            type: $type,
            createdBy: $createdBy,
            space: $resolvedSpace->id,
            name: $name,
            title: $title,
            members: $members,
            extraData: $extraData,
        ));

        if (! $channel->space->equals($resolvedSpace->id)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return $channel;
    }

    public function channel(SpaceId $space, ChannelId $channel): ChannelView
    {
        $resolved = $this->channels->find(new FindChannel($channel, $space));

        if (! $resolved->space->equals($space)) {
            throw new DomainException('chat_channel_space_mismatch');
        }

        return $resolved;
    }

    public function listChannels(
        SpaceId $space,
        ActorRef $viewer,
        ?string $type = null,
        ?string $cursor = null,
        int $limit = 50,
    ): Page {
        return $this->channels->query(new QueryChannels(
            viewer: $viewer,
            space: $space,
            type: $type,
            cursor: $cursor,
            limit: $limit,
        ));
    }

    public function sendText(
        SpaceId $space,
        ChannelId $channel,
        ActorRef $sender,
        string $body,
        ?string $clientMessageId = null,
        ?MessageId $replyTo = null,
    ): SendMessageResult {
        $this->channel($space, $channel);

        return $this->messages->send(new SendMessage(
            channel: $channel,
            sender: $sender,
            content: MessageDocument::fromPlainText($body),
            space: $space,
            clientMessageId: $clientMessageId,
            replyTo: $replyTo,
        ));
    }

    public function history(
        SpaceId $space,
        ChannelId $channel,
        ?string $cursor = null,
        int $limit = 50,
    ): Page {
        $this->channel($space, $channel);

        return $this->messages->history(new MessageHistory(
            channel: $channel,
            space: $space,
            cursor: $cursor,
            limit: $limit,
        ));
    }
}
