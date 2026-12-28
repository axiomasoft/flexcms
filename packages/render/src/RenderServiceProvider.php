<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use FlexCMS\Render\Assets\CollectAssets;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Binds stateless CMS Render services without touching migrations or Storefront packages.
 */
final class RenderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BlockDataSourceRegistry::class);
        $this->app->singletonIf(BlockCompilePolicy::class, static fn (): BlockCompilePolicy => new BlockCompilePolicy);
        $this->app->bind(CompileBlocks::class, static fn (Application $app): CompileBlocks => new CompileBlocks(
            checkOverride: $app->make(CheckOverride::class),
            policy: $app->make(BlockCompilePolicy::class),
        ));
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
