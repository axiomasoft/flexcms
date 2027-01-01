<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

final readonly class PublicationCacheOptions
{
    public function __construct(
        public ?string $releaseStore,
        public ?string $candidateStore,
        public ?string $pageStore,
        public int $pageTtlSeconds,
    ) {}
}
