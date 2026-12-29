<?php

declare(strict_types=1);

namespace Commerz\Quotes\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Packman\Attributes\Api;

/** The delivery method the buyer chose; the delivery stage prices it. */
#[Api(since: '0.1')]
final readonly class DeliverySelection
{
    public function __construct(
        public string $methodCode,
        public Address $address,
        public Parcel $parcel,
        public ?DeliveryMode $mode = null,
        public ?PickupPointDestination $pickupPoint = null,
    ) {
        if ($methodCode === '') {
            throw new InvalidCommand('methodCode', 'must not be empty', 'quotes.invalid_delivery');
        }

        if ($pickupPoint !== null && $mode !== null && $pickupPoint->mode !== $mode) {
            throw new InvalidCommand('pickupPoint', "pickupPoint mode '{$pickupPoint->mode->value}' does not match '{$mode->value}'", 'quotes.invalid_delivery');
        }
    }
}
