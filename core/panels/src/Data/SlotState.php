<?php

declare(strict_types=1);

namespace Flex\Panels\Data;

final readonly class SlotState
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public int $version = 1,
        public bool $readOnly = false,
    ) {}
}
