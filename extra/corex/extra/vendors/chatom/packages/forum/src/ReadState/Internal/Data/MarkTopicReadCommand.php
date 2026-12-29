<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Packman\Attributes\Internal;

/**
 * Command describing a read-watermark advance on a topic: the topic channel, the
 * reader and the target position — EITHER an explicit post_number OR a message_id to
 * resolve to its ordinal within the topic (exactly one is set). The single input of the
 * forum.mark-read operation — built by the controller from the resolved channel +
 * validated request, never a Request itself.
 *
 * The reader is a Actor object (not an id) so the stages read its key directly; the
 * channel is the already-resolved Channel, whose membership the Authorize stage checks.
 * When $messageId is set the Persist stage resolves it to a post ordinal (space-aware)
 * and rejects a message not in the topic (422).
 */
#[Internal]
final readonly class MarkTopicReadCommand
{
    public function __construct(
        public ChannelSnapshot $channel,
        public Actor $reader,
        public ?int $postNumber = null,
        public ?string $messageId = null,
    ) {}
}
