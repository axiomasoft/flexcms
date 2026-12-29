<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/** Core owns policy, membership, grants and current locked authorization. */
#[Internal]
final readonly class ForumModerationAuthorization
{
    public function __construct(private ForumActorGuard $guard) {}

    public function canFlag(ChannelSnapshot $channel, Actor $actor, ?OperationContext $context = null): bool
    {
        return $this->guard->allows($channel, $actor, null, false, $context);
    }

    public function canModerate(ChannelSnapshot $channel, Actor $actor, ?OperationContext $context = null): bool
    {
        $write = $context instanceof OperationContext && in_array($context->operation(), [ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST], true);

        return $this->guard->allows($channel, $actor, ChannelAction::DeleteAnyMessage, $write, $context);
    }
}
