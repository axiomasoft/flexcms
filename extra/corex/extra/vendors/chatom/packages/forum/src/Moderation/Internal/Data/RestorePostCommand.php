<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageSnapshot;
use Packman\Attributes\Internal;

/**
 * Command describing a moderator RESTORE of a hidden forum post: the post, its channel and the
 * acting moderator. The single input of the forum.restore-post operation — built by the
 * controller from the resolved message + channel and validated request, never a Request itself.
 */
#[Internal]
final readonly class RestorePostCommand
{
    public function __construct(
        public MessageSnapshot $message,
        public ChannelSnapshot $channel,
        public Actor $actor,
        public int $expectedRevision,
    ) {}
}
