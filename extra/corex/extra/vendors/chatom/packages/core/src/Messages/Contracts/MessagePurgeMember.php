<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Own-table cleanup inside the core purge transaction. Every veto runs before cleanup. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MessagePurgeMember
{
    public function blocksPurge(SpaceId $space, MessageId $message): bool;

    public function purge(SpaceId $space, MessageSnapshot $message): void;
}
