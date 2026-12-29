<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
/** Predicate for the withheld/moderator branch only; channel/deleted restrictions remain core-owned. */
interface MessageListingPolicy
{
    public function constrain(Builder $coreVisibleMessages, SpaceId $space, ActorRef $viewer): void;
}
