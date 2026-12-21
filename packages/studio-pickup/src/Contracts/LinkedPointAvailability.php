<?php

declare(strict_types=1);

namespace Studio\Pickup\Contracts;

final readonly class LinkedPointAvailability
{
    public function __construct(
        public bool $exists,
        public bool $available,
        public ?string $operationalAddress = null,
        public ?string $reason = null,
    ) {}
}
