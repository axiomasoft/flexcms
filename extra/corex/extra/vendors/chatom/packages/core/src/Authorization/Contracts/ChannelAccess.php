<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Data\AccessDecision;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelAccess
{
    public function view(SpaceId $space, ChannelId $channel, ActorRef $actor): bool;

    public function decide(SpaceId $space, ChannelId $channel, ActorRef $actor, GrantableAction $action): AccessDecision;

    public function lock(OperationContext $context, ChannelId $channel): LockedChannel;

    public function reauthorize(OperationContext $context, LockedChannel $channel, ?GrantableAction $action, ChannelAccessIntent $intent = ChannelAccessIntent::Read): AuthorizedChannel;
}
