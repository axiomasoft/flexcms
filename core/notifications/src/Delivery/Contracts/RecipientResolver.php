<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Delivery\Contracts;

use FlexCMS\Notifications\Delivery\Data\DeliveryTarget;
use FlexCMS\Notifications\Delivery\Data\RecipientReference;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RecipientResolver
{
    public function resolve(NotificationContext $context, RecipientReference $recipient, string $channel): ?DeliveryTarget;
}
