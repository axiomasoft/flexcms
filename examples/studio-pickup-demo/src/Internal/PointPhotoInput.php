<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Internal;

final readonly class PointPhotoInput
{
    public function __construct(
        public string $fileRef,
        public string $alt,
        public bool $decorative = false,
    ) {}
}
