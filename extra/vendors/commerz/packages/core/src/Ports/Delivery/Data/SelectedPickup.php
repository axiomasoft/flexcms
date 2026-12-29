<?php

declare(strict_types=1);

namespace Commerz\Ports\Delivery\Data;

use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Packman\Attributes\Api;

/** A validated pickup point resolution with its physical record id and authoritative point snapshot. */
#[Api(since: '0.1')]
final readonly class SelectedPickup
{
    public function __construct(
        public string $recordId,
        public PickupPoint $point,
        public string $methodCode,
        public DeliveryMode $mode,
    ) {}

    public function toDestination(?string $recipientName = null, ?string $recipientPhone = null): PickupPointDestination
    {
        return $this->point->toDestination($recipientName, $recipientPhone);
    }
}
