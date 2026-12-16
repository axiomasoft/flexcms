<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class RouteContribution
{
    public function __construct(
        public string $locale,
        public string $path,
        public string $owner,
        public string $target,
        public string $kind = 'canonical',
        public bool $indexable = true,
        public ?string $entityId = null,
        public ?string $entityType = null,
        public ?string $redirectToPath = null,
    ) {}
}
