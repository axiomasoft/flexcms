<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class SelectPickup extends CartCommand
{
    protected const OPERATION = 'storefront.pickup.v1';

    protected const FIELDS = 3;

    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        $point = config('storefront.pickup');
        $requested = $input['pickupRef'] ?? null;
        if (! is_array($requested) || count($requested) !== 2 || ($requested['provider'] ?? null) !== $point['provider']
            || ($requested['code'] ?? null) !== $point['code']) {
            throw new \InvalidArgumentException;
        }

        return $this->result(Sales::conditionalCartChanges()->pickup(new ChangePickup(
            new CartId($input['cartId']), $input['expectedVersion'],
            new PickupChoice('pickup', DeliveryMode::LocalPickup, $point['provider'], $point['code']),
        )));
    }
}
