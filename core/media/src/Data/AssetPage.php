<?php

declare(strict_types=1);

namespace CoreX\Media\Data;

final readonly class AssetPage
{
    /**
     * @param  list<AssetRecord>  $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
