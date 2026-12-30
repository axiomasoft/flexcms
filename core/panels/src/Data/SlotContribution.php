<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

final readonly class SlotContribution
{
    public function __construct(
        public string $slot,
        public string $component,
        public int $priority = 0,
        public ?string $permission = null,
    ) {}
}
