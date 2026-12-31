<?php

declare(strict_types=1);

namespace Flex\Publication\Data;

final readonly class PublishedGrantKey
{
    public function __construct(
        public string $grantId,
        public int $version,
        public ?string $profile = null,
    ) {}
}
