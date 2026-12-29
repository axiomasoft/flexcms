<?php

declare(strict_types=1);

namespace Chatom\ReadState\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\ReadBy;
use Chatom\ReadState\Data\TotalUnread;
use Chatom\ReadState\Data\UnreadCount;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface ReadState
{
    public function markRead(MarkRead $command): void;

    public function unreadCount(UnreadCount $query): int;

    public function totalUnread(TotalUnread $query): int;

    /** @return list<ActorRef> */
    public function readBy(ReadBy $query): array;
}
