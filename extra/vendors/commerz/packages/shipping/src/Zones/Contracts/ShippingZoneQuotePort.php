<?php

declare(strict_types=1);

namespace Commerz\Shipping\Zones\Contracts;

use Commerz\Shipping\Options\Contracts\ShippingZoneQuotePort as OptionsShippingZoneQuotePort;
use Packman\Attributes\Api;

/** Compatibility home for the neutral zone quote port. */
#[Api(since: '0.1')]
interface ShippingZoneQuotePort extends OptionsShippingZoneQuotePort {}
