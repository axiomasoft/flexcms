<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Pre-resolved presentation DTO for a single block instance on a page.
 */
final readonly class BlockPresentation
{
    public function __construct(
        public string $instanceId,
        public string $blockKey,
        public ?string $variant,
        public string $slot,
        public object $viewData,
    ) {}
}
