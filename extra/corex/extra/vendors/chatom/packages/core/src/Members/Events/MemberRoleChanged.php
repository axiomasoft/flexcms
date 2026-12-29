<?php

declare(strict_types=1);

namespace Chatom\Members\Events;

use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MemberRoleChanged
{
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MemberView $member,
        public MemberRole $previousRole,
    ) {}
}
