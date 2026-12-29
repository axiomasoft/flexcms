<?php

declare(strict_types=1);

namespace Chatom\Members\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use Packman\Attributes\Api;

/** $revision is the optimistic-lock token ChangeMemberRole::$expectedRevision takes. */
#[Api(since: '1.0')]
final readonly class MemberView
{
    public function __construct(
        public ChannelId $channel,
        public ActorRef $actor,
        public MemberRole $role,
        public string $notifications,
        public DateTimeImmutable $joinedAt,
        public ?DateTimeImmutable $leftAt,
        public ?DateTimeImmutable $mutedUntil,
        public ?DateTimeImmutable $lastReadAt,
        public ?MessageId $lastReadMessage,
        public int $revision,
    ) {}
}
