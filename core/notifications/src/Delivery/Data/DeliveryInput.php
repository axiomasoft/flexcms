<?php

declare(strict_types=1);

namespace Flex\Notifications\Delivery\Data;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DeliveryInput
{
    /** Immutable JSON value. */
    public function __construct(public string $deliveryKey, public int $attemptEpoch, public DeliveryTarget $target, public JsonDocument $message, public NotificationContext $context, public string $messageSha256, public string $templateVersion, public string $policyVersion, public string $driverVersion) {}
}
