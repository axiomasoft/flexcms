<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

/**
 * Declares the CMS Render module for Packman module discovery without database tables.
 */
final class RenderModule extends ModuleDefinition
{
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcms/render')
            ->title('CMS Render')
            ->description('Block registry compiler, theme layer resolution, asset manifests, and Blade rendering.');
    }
}
