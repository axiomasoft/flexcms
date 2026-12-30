<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Notifications\Delivery\Contracts\NotificationChannelDriver;
use FlexCMS\Notifications\Delivery\Data\ChannelDescriptor;
use FlexCMS\Notifications\Delivery\Data\DeliveryInput;
use FlexCMS\Notifications\Delivery\Data\DeliveryOutcome;
use FlexCMS\Notifications\Delivery\Enums\DeliveryOutcomeKind;
use Packman\Attributes\Internal;

#[Internal]
final class InAppChannelDriver implements NotificationChannelDriver
{
    public function descriptor(): ChannelDescriptor
    {
        return new ChannelDescriptor(
            key: 'in_app',
            version: '1',
            supportsIdempotency: true,
            supportsReconciliation: true,
            dedupWindowSeconds: null,
            dedupScope: 'delivery_key',
        );
    }

    public function send(DeliveryInput $input): DeliveryOutcome
    {
        return new DeliveryOutcome(kind: DeliveryOutcomeKind::Completed, providerRef: $input->deliveryKey, retryAfter: null, reason: 'stored-in-app');
    }

    public function reconcile(DeliveryInput $input): DeliveryOutcome
    {
        return new DeliveryOutcome(kind: DeliveryOutcomeKind::Completed, providerRef: $input->deliveryKey, retryAfter: null, reason: 'stored-in-app');
    }
}
