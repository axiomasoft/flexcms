<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

final readonly class PointerState
{
    public function __construct(
        public string $currentLink,
        public string $targetPath,
        public string $releaseId,
        public bool $exists,
        public int $deviceId = 0,
    ) {}
}
