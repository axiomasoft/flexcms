<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Messages\Data\MessageSnapshot;
use Packman\Attributes\Internal;

/**
 * Command describing a moderator HIDE of a forum post: the post, its channel, the acting
 * moderator and the optional coded reason + free-text note the audit row records. The single
 * input of the forum.hide-post operation — built by the controller from the resolved message +
 * channel and validated request, never a Request itself.
 */
#[Internal]
final readonly class HidePostCommand
{
    public function __construct(
        public MessageSnapshot $message,
        public ChannelSnapshot $channel,
        public Actor $actor,
        public int $expectedRevision,
        public ?string $reasonCode = null,
        public ?string $note = null,
    ) {}
}
