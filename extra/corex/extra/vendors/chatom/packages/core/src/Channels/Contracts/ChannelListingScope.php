<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Data\OwnedTimestampReference;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelListingScope
{
    public function constrain(Builder $ownedQuery, SpaceId $space, ActorRef $viewer, ChannelReference $reference): void;

    public function whereActivityAfter(Builder $ownedQuery, SpaceId $space, ChannelReference $channel, OwnedTimestampReference $lastScored): void;
}
