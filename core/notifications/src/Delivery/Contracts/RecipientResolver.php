<?php

declare(strict_types=1);

namespace Flex\Notifications\Delivery\Contracts;

use Flex\Notifications\Delivery\Data\DeliveryTarget;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RecipientResolver
{
    public function resolve(NotificationContext $context, RecipientReference $recipient, string $channel): ?DeliveryTarget;
}
