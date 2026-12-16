<?php

declare(strict_types=1);

namespace Studio\Pickup\Internal;

final readonly class PointPhotoInput
{
    public function __construct(
        public string $fileRef,
        public string $alt,
        public bool $decorative = false,
    ) {}
}
