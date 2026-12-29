<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PaginationLimits
{
    public function __construct(
        public int $defaultLimit,
        public int $maxLimit,
    ) {}

    public function clamp(?int $requested): int
    {
        return min($requested ?? $this->defaultLimit, $this->maxLimit);
    }
}
