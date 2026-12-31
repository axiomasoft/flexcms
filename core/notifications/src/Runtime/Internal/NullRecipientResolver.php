<?php

declare(strict_types=1);

namespace Flex\Notifications\Runtime\Internal;

use Flex\Notifications\Delivery\Contracts\RecipientResolver;
use Flex\Notifications\Delivery\Data\DeliveryTarget;
use Flex\Notifications\Delivery\Data\RecipientReference;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Internal;

#[Internal]
final class NullRecipientResolver implements RecipientResolver
{
    public function resolve(NotificationContext $context, RecipientReference $recipient, string $channel): ?DeliveryTarget
    {
        return $channel === 'in_app'
            ? new DeliveryTarget(channel: 'in_app', reference: $recipient->id)
            : null;
    }
}
