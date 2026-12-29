<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Models\Reaction;
use Packman\Attributes\Internal;

/**
 * Rows locked for one reaction command (channel, membership, message, reaction key).
 */
#[Internal]
final readonly class ReactionTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?ChannelMember $member,
        public ?Message $message,
        public ?Reaction $reaction,
        public ActorRef $userId,
        public string $emoji,
        public ?string $space,
    ) {}
}
