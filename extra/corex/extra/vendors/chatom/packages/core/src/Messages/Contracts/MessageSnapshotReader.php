<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageSnapshotReader
{
    public function find(SpaceId $space, MessageId $id): ?MessageSnapshot;

    /** @param list<MessageId> $ids
     * @return list<MessageSnapshot> Caller order; missing omitted; duplicates removed. Maximum 500 IDs.
     */
    public function findMany(SpaceId $space, array $ids): array;
}
