<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Media\Contracts\MediaPolicy;
use CoreX\Media\Files\Contracts\MediaLibrary;
use FlexCMS\MediaPublication\Filament\MediaFilamentPlugin;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;

final class MediaPublicationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->resolved(MediaLibrary::class)) {
            throw new \LogicException('Media policy must precede MediaLibrary');
        }
        if (class_exists(AdminPanelPluginRegistry::class)) {
            $this->app->afterResolving(AdminPanelPluginRegistry::class, static function (AdminPanelPluginRegistry $registry): void {
                $registry->register('admin', MediaFilamentPlugin::make());
            });
        }
        $this->app->extend(WorkPrincipalAuthority::class, static function (mixed $sites): Internal\ConversionAuthority {
            if (! $sites instanceof WorkPrincipalAuthority) {
                throw new \LogicException('Expected WorkPrincipalAuthority.');
            }

            return new Internal\ConversionAuthority($sites);
        });
        SchemaExtensions::registerProviders($this->app, Internal\SchemaSets::class);
        $this->app->scoped(Internal\UploadAttempt::class);
        $this->app->scoped(MediaPolicy::class, SiteMediaPolicy::class);
        $this->app->scoped(Contracts\MediaGrantRepository::class, Internal\Grants::class);
        $this->app->scoped('flexcms.recovery.media_grants', Internal\Grants::class);
        $this->app->make('config')->set('corex-media.conversion.thumbnail', [
            'max_width' => 960, 'max_height' => 960, 'max_pixels' => 8000000, 'max_output_bytes' => 2097152,
        ]);
        $this->app->make('config')->set('corex-media.conversion.profiles', [
            'thumb' => ['max_width' => 400, 'max_height' => 400],
            'medium' => ['max_width' => 960, 'max_height' => 960],
            'large' => ['max_width' => 1920, 'max_height' => 1920],
        ]);
        $this->app->bind(MediaManager::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('media-admin', __DIR__.'/../resources/views');
        }
        Route::middleware('web')->post('api/media/sources', [MediaRoutes::class, 'store']);
        Route::middleware('web')->get('api/media/sources', [MediaRoutes::class, 'sources']);
        Route::middleware('web')->get('api/media/sources/{source}/thumbnail', [MediaRoutes::class, 'thumbnail']);
        Route::get('media/{grant}/{version}', [MediaRoutes::class, 'read']);
    }
}
