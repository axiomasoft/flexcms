<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Packman\Attributes\Internal;

/**
 * Rows locked for one pin command (channel, membership, message, pin key).
 */
#[Internal]
final readonly class PinTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?ChannelMember $member,
        public ?Message $message,
        public ?Pin $pin,
        public ActorRef $pinnedBy,
        public ?string $space,
    ) {}
}
