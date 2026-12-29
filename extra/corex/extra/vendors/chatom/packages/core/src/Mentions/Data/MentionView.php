<?php

declare(strict_types=1);

namespace Chatom\Mentions\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MentionView
{
    public function __construct(
        public string $id,
        public MessageId $message,
        public ChannelId $channel,
        public ActorRef $mentioned,
        public DateTimeImmutable $createdAt,
        public ?MessageView $messageView = null,
    ) {}
}
