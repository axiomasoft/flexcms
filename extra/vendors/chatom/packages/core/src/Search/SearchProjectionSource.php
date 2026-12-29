<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Current authoritative repair input. Locks channel before message; returns no ORM/query objects. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SearchProjectionSource
{
    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot;
}
