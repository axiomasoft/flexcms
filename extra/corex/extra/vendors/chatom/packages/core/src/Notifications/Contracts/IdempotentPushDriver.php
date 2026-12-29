<?php

declare(strict_types=1);

namespace Chatom\Notifications\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Data\PushNotificationData;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Optional receiver deduplication. Retain keys at least through the delivery redrive horizon. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface IdempotentPushDriver extends PushDriver
{
    public function sendIdempotent(ActorRef $recipient, PushNotificationData $notification, string $idempotencyKey): void;
}
