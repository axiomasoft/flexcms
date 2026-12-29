<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
/** Implement alongside a host view policy, or explicitly bind this adapter. The query is core-owned. */
interface ChannelListingPolicy
{
    public function constrain(Builder $coreChannelIds, SpaceId $space, ActorRef $viewer): void;
}
