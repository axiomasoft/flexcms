<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Packman\Attributes\Internal;

/**
 * Command describing an accepted-answer stamp: the topic, its channel, the id of the
 * post to mark as its answer and the acting member. The single input of the
 * forum.accept-answer operation — built by the controller from the resolved topic +
 * channel + acting Actor, never a Request itself.
 *
 * The topic and its channel are already-resolved models (the grant is checked on the
 * channel); the post is resolved by the Persist stage, after the grant, so an
 * unauthorized actor learns nothing about which posts exist.
 */
#[Internal]
final readonly class AcceptAnswerCommand
{
    public function __construct(
        public ForumTopic $topic,
        public ChannelSnapshot $channel,
        public string $messageId,
        public Actor $acceptor,
    ) {}
}
