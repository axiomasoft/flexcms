<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Data\MessageReference;
use Chatom\Messages\Enums\MessageMatch;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageListingScope
{
    public function constrain(Builder $ownedQuery, SpaceId $space, ActorRef $viewer, MessageReference $reference, MessageMatch $match = MessageMatch::Visible): void;

    public function constrainStream(Builder $ownedQuery, SpaceId $space, MessageReference $reference, MessageMatch $match = MessageMatch::Visible): void;
}
