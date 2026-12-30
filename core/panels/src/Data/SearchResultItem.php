<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

final readonly class SearchResultItem
{
    /**
     * @param  array<string, string>  $details
     */
    public function __construct(
        public string $title,
        public string $url,
        public string $category,
        public array $details = [],
        public ?string $entityType = null,
        public ?string $entityId = null,
    ) {}
}
