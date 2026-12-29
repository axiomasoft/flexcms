<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Packman\Attributes\Internal;

/**
 * Channel and target membership rows locked for update inside one space transaction.
 */
#[Internal]
final readonly class MembershipTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ActorRef $userId,
        public ?ChannelMember $member,
        public ?string $space,
    ) {}
}
