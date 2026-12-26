<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Pre-resolved page presentation input for RenderPage::handle() (no DB or Eloquent models).
 */
final readonly class PagePresentation
{
    /**
     * @param  list<BlockPresentation>  $blocks
     */
    public function __construct(
        public string $pageId,
        public string $theme,
        public array $blocks,
        public BlockRegistry $registry,
    ) {}
}
