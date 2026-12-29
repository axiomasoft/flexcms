<?php

declare(strict_types=1);

namespace Commerz\Ports\Delivery\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Packman\Attributes\Api;

/** A buyer's choice of pickup delivery method and point identified strictly by (provider, code). */
#[Api(since: '0.1')]
final readonly class PickupChoice
{
    public function __construct(
        public string $methodCode,
        public DeliveryMode $mode,
        public string $provider,
        public string $code,
        public ?string $recipientName = null,
        public ?string $recipientPhone = null,
    ) {
        if (trim($methodCode) === '' || strlen($methodCode) > 64) {
            throw new InvalidCommand('methodCode', 'must be 1..64 bytes', 'delivery.invalid_pickup_destination');
        }

        if (! $mode->requiresPickupPoint()) {
            throw new InvalidCommand('mode', 'pickup choice mode must be pickup_point or local_pickup', 'delivery.invalid_pickup_destination');
        }

        if (trim($provider) === '' || strlen($provider) > 64) {
            throw new InvalidCommand('provider', 'must be 1..64 bytes', 'delivery.invalid_pickup_destination');
        }

        if (trim($code) === '' || strlen($code) > 191) {
            throw new InvalidCommand('code', 'must be 1..191 bytes', 'delivery.invalid_pickup_destination');
        }
    }
}
