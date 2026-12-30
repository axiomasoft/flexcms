<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Notifications\Delivery\Contracts\RecipientResolver;
use FlexCMS\Notifications\Delivery\Data\DeliveryTarget;
use FlexCMS\Notifications\Delivery\Data\RecipientReference;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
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
