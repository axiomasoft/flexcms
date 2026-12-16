<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class PublishedGrantKey
{
    public function __construct(
        public string $grantId,
        public int $version,
        public ?string $profile = null,
    ) {}
}
