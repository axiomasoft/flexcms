<?php

declare(strict_types=1);

namespace Chatom\Notifications\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Data\PushNotificationData;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Delivers push notifications to offline recipients. Null by default; FCM/APNs
 * implementations are add-ons.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PushDriver
{
    public function send(ActorRef $recipient, PushNotificationData $notification): void;

    /**
     * @param  list<ActorRef>  $recipients
     */
    public function sendBulk(array $recipients, PushNotificationData $notification): void;
}
