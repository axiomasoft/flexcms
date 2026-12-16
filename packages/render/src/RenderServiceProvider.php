<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use FlexCMS\Render\Assets\CollectAssets;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;
use Illuminate\Support\ServiceProvider;

/**
 * Binds stateless CMS Render services without touching migrations or Storefront packages.
 */
final class RenderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        require_once dirname(__DIR__) . '/autoload.php';

        $this->app->bind(CompileBlocks::class);
        $this->app->bind(BuildLayers::class);
        $this->app->bind(CheckOverride::class);
        $this->app->bind(ResolveVariant::class);
        $this->app->bind(CollectAssets::class);
        $this->app->bind(RenderPage::class);
    }

    public function boot(): void
    {
        // Render owns no migrations, routes, or runtime directory scans.
    }
}
