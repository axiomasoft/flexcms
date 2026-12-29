<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ForumSearchHitView
{
    public function __construct(
        public MessageId $messageId,
        public ChannelId $topicId,
        public string $topicSlug,
        public string $excerpt,
        public ActorRef $author,
        public DateTimeImmutable $createdAt,
    ) {}
}
