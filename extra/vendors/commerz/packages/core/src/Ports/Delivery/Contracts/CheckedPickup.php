<?php

declare(strict_types=1);

namespace Commerz\Ports\Delivery\Contracts;

use Commerz\Context\CommerceContext;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\SelectedPickup;
use Packman\Attributes\Api;

/**
 * Resolves and validates a pickup point choice strictly by (provider, code), mode, channel method availability,
 * and parcel limits. Provided by `axiomasoft/commerz-shipping` when installed.
 */
#[Api(since: '0.1')]
interface CheckedPickup
{
    public function resolve(CommerceContext $context, PickupChoice $choice, Parcel $parcel): SelectedPickup;
}
