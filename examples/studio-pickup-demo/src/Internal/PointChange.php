<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Internal;

final readonly class PointChange
{
    /**
     * @param  ?list<PointPhotoInput>  $photos  When non-null, replaces ordered photo positions atomically
     * @param  array<string, mixed>  $extraFields  Used to reject forbidden Shipping/unknown attributes before transaction
     */
    public function __construct(
        public string $id,
        public string $cityId,
        public string $title,
        public ?string $address = null,
        public ?string $hoursText = null,
        public ?string $provider = null,
        public ?string $pointCode = null,
        public ?string $district = null,
        public bool $hasDistrict = false,
        public ?array $photos = null,
        public array $extraFields = [],
    ) {}
}
