<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class WarmResult
{
    /** @param list<string> $cacheKeys */
    public function __construct(
        public string $status,
        public int $generation,
        public int $warmedPages,
        public array $cacheKeys = [],
    ) {}
}
