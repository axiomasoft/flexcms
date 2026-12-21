<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

final readonly class PointerResult
{
    public function __construct(
        public bool $switched,
        public string $currentLink,
        public string $previousTarget,
        public string $newTarget,
        public string $releaseId,
    ) {}
}
