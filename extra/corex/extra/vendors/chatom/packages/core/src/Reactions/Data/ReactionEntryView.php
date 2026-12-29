<?php

declare(strict_types=1);

namespace Chatom\Reactions\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReactionEntryView
{
    public function __construct(
        public string $id,
        public MessageId $message,
        public ActorRef $actor,
        public string $emoji,
        public ?DateTimeImmutable $createdAt,
    ) {}
}
