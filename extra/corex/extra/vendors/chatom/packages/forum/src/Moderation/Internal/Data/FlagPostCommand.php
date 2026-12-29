<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageSnapshot;
use Packman\Attributes\Internal;

/**
 * Command describing a community FLAG (report) of a forum post: the post, its channel, the
 * reporting member and the reason text. The single input of the forum.flag-post operation —
 * built by the controller from the resolved message + channel and validated request, never a
 * Request itself.
 */
#[Internal]
final readonly class FlagPostCommand
{
    public function __construct(
        public MessageSnapshot $message,
        public ChannelSnapshot $channel,
        public Actor $flagger,
        public string $reason,
    ) {}
}
