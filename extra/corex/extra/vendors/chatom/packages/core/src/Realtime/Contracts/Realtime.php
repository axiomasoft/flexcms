<?php

declare(strict_types=1);

namespace Chatom\Realtime\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\MarkOffline;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Realtime\Data\PresenceOf;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\StopTyping;
use Chatom\Realtime\Data\TypingIn;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface Realtime
{
    public function startTyping(StartTyping $command): void;

    public function stopTyping(StopTyping $command): void;

    /** @return list<ActorRef> */
    public function typing(TypingIn $query): array;

    public function heartbeat(Heartbeat $command): void;

    public function markOffline(MarkOffline $command): void;

    public function isOnline(PresenceOf $query): bool;

    public function lastSeen(PresenceOf $query): ?DateTimeImmutable;

    /** @return list<ActorRef> */
    public function online(OnlineIn $query): array;
}
