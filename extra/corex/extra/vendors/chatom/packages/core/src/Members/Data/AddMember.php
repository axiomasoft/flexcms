<?php

declare(strict_types=1);

namespace Chatom\Members\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AddMember
{
    public function __construct(
        public ChannelId $channel,
        public ActorRef $member,
        public MemberRole $role = MemberRole::Member,
        public ?ActorRef $actor = null,
        public ?SpaceId $space = null,
    ) {}
}
