<?php

declare(strict_types=1);

namespace FlexCMS\Render;

/**
 * Separates public rendering from authenticated preview rendering with studio trace metadata.
 */
enum RenderMode: string
{
    case Public = 'public';
    case Preview = 'preview';
}
