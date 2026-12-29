<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface ChannelSnapshotReader
{
    public function find(SpaceId $space, ChannelId $id): ?ChannelSnapshot;

    /**
     * @param  list<ChannelId>  $ids
     * @return list<ChannelSnapshot> Input order, duplicates removed; missing/deleted omitted. Maximum 100 IDs.
     */
    public function findMany(SpaceId $space, array $ids): array;
}
