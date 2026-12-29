<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Contracts;

interface DistrictDirectory
{
    public function resolve(string $cityId, ?string $address, ?string $provider, ?string $pointCode): DistrictResolution;

    public function digest(): string;
}
