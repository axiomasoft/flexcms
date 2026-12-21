<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Active theme selection for a site in BuildLayers::handle().
 */
final readonly class ThemeSelection
{
    public function __construct(
        public string $theme,
    ) {}
}
