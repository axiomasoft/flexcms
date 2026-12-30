<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Narrow Store/Shipping adapter port for linked pickup cards ({provider, code}).
 * Absent in pure CMS; present only when Store/Shipping is enabled.
 * Never copies pricing, operational address, or shipping state into cst_pickup_points.
 */
interface LinkedPointAdapter
{
    public function check(ExecutionContext $scope, string $provider, string $code): LinkedPointAvailability;
}
