<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Data\MemberView;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface Authorizer
{
    public function memberOf(ChannelId $channel, ActorRef $actor, ?SpaceId $space = null): ?MemberView;

    public function can(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): bool;

    /** @throws ActionNotAllowedException */
    public function authorize(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): void;
}
