<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Packman\Attributes\Internal;

/**
 * Command describing a moderator RESOLVE of an open community flag: the flag, the channel of
 * the flagged post (where the DeleteAnyMessage grant is checked) and the resolving moderator.
 * The single input of the forum.resolve-flag operation.
 */
#[Internal]
final readonly class ResolveFlagCommand
{
    public function __construct(
        public ForumFlag $flag,
        public ChannelSnapshot $channel,
        public Actor $resolver,
    ) {}
}
