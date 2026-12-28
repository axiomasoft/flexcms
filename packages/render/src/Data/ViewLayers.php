<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use DomainException;

/**
 * Site- and release-bound view layers produced by BuildLayers::handle().
 */
final readonly class ViewLayers
{
    /**
     * @param  array<string, array<string, array<string, array<string, mixed>>>>  $blocks
     */
    public function __construct(
        public string $siteId,
        public string $releaseId,
        public string $theme,
        public ?string $parentTheme,
        public array $blocks,
    ) {}

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function forBlock(string $blockKey): array
    {
        if (! isset($this->blocks[$blockKey])) {
            throw new DomainException("unknown_block:{$blockKey}");
        }

        return $this->blocks[$blockKey];
    }
}
