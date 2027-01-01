<?php

declare(strict_types=1);

namespace Flex\Render;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Foundation\Contracts\DoctorCheck;
use Flex\Render\Assets\CollectAssets;
use Flex\Render\Config\RenderConfigSection;
use Flex\Render\Config\ThemeplyConfigSection;
use Flex\Render\Console\CompileBlocksCommand;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleaseDoctorCheck;
use Flex\Render\Release\BlockReleases;
use Flex\Render\Themes\BuildLayers;
use Flex\Render\Themes\BuildTokens;
use Flex\Render\Themes\CheckOverride;
use Flex\Render\Themes\ThemeAuditor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Config\Laravel\RuntimeConfigGate;

/**
 * Binds stateless CMS Render services without touching migrations or Storefront packages.
 */
final class RenderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/flex-render.php', 'flex-render');
        Configuration::register($this->app, new RenderConfigSection, new ThemeplyConfigSection);
        $this->app->singletonIf(BlockReleases::class, static fn (Application $app): BlockReleases => BlockReleases::forApplication($app->basePath()));
        $this->app->singletonIf(BlockRegistry::class, static fn (Application $app): BlockRegistry => $app->make(BlockReleases::class)->active());
        $this->app->singleton(BlockReleaseDoctorCheck::class, static fn (Application $app): BlockReleaseDoctorCheck => new BlockReleaseDoctorCheck(
            releases: $app->make(BlockReleases::class),
        ));
        $this->app->tag([BlockReleaseDoctorCheck::class], DoctorCheck::class);
        $this->app->singleton(BlockDataSourceRegistry::class);
        $this->app->singletonIf(BlockCompilePolicy::class, static fn (): BlockCompilePolicy => new BlockCompilePolicy);
        $this->app->bind(CompileBlocks::class, static fn (Application $app): CompileBlocks => new CompileBlocks(
            checkOverride: $app->make(CheckOverride::class),
            policy: $app->make(BlockCompilePolicy::class),
        ));
        $this->app->bind(BuildLayers::class);
        $this->app->bind(BuildTokens::class);
        $this->app->bind(CheckOverride::class);
        $this->app->bind(ThemeAuditor::class, static fn (Application $app): ThemeAuditor => new ThemeAuditor(
            buildTokens: $app->make(BuildTokens::class),
        ));
        $this->app->bind(ResolveVariant::class);
        $this->app->bind(CollectAssets::class);
        $this->app->bind(RenderPage::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CompileBlocksCommand::class]);
            RuntimeConfigGate::allowBuildCommand($this->app, 'flex:blocks:compile');
        }
    }
}
