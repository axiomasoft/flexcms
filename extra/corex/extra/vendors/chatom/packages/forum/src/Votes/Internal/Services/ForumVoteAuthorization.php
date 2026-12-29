<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/** Core owns policy, membership, grants and current locked authorization. */
#[Internal]
final readonly class ForumVoteAuthorization
{
    public function __construct(private ForumActorGuard $guard) {}

    public function canVote(ChannelSnapshot $channel, Actor $actor, ?OperationContext $context = null): bool
    {
        return $this->guard->allows($channel, $actor, ChannelAction::InteractWithExtension, true, $context);
    }
}
