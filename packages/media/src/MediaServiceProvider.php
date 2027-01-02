<?php

declare(strict_types=1);

namespace Flex\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Contracts\AssetConversionResolver;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Contracts\AssetUsageProvider;
use Flex\Dam\Events\AssetRevoked;
use Flex\Foundation\Config\Data\ApplicationOptions;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Recovery\Contracts\RestrictionOwner;
use Flex\Media\Config\MediaConfigSection;
use Flex\Media\Data\MediaOptions;
use Flex\Media\Delivery\CdnPurgeAdapter;
use Flex\Media\Delivery\HostSignedUrlSigner;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Delivery\NullCdnPurgeAdapter;
use Flex\Media\Delivery\PlacementImageController;
use Flex\Media\Delivery\PurgeCdnOnAssetRevoked;
use Flex\Media\Delivery\SiteDirectoryContextResolver;
use Flex\Media\Filament\MediaPicker;
use Flex\Media\Publication\ConfirmPlacements;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Publication\PreparePagePlacements;
use Flex\Media\Usage\CmsPlacementUsageProvider;
use Flex\Media\Usage\PlacementRepository;
use Flex\Media\View\ImageComponent;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Http\SiteRoutes;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Laravel\SchemaExtensions;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;

final class MediaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Configuration::register($this->app, new MediaConfigSection);
        SchemaExtensions::registerProviders($this->app, MediaSchemaSets::class);

        $this->app->singleton(MediaUrlBuilder::class);
        $this->app->singleton(CdnPurgeAdapter::class, NullCdnPurgeAdapter::class);
        $this->app->singleton(PurgeCdnOnAssetRevoked::class);

        $this->app->bind(DirectContentUrlSigner::class, static function (Application $app): HostSignedUrlSigner {
            $application = $app->make(ApplicationOptions::class);
            $media = $app->make(MediaOptions::class);

            // The signer rejects missing or short keys. Never derive one from predictable padding.
            return new HostSignedUrlSigner(
                baseUrl: $application->url,
                signingKey: $media->signingKey ?? $application->key ?? '',
            );
        });

        $this->app->scoped(PlacementRepository::class, static fn (Application $app): PlacementRepository => new PlacementRepository(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));

        $this->app->scoped(CmsPlacementUsageProvider::class, static fn (Application $app): CmsPlacementUsageProvider => new CmsPlacementUsageProvider(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));
        $this->app->tag(CmsPlacementUsageProvider::class, AssetUsageProvider::class);

        $this->app->scoped(MediaSiteContextResolver::class, static function (Application $app): SiteDirectoryContextResolver {
            $installation = $app->make(ConfiguredInstallation::class);

            return new SiteDirectoryContextResolver(
                sites: $app->make(SiteDirectory::class),
                installationId: $installation->installationId,
                restoreEpoch: $installation->restoreEpoch,
            );
        });

        $this->app->scoped(MediaController::class, static fn (Application $app): MediaController => new MediaController(
            assets: $app->make(AssetManager::class),
            sites: $app->make(MediaSiteContextResolver::class),
            accessChecker: $app->make(AccessChecker::class),
            placements: $app->make(PlacementRepository::class),
            conversions: $app->bound(AssetConversionResolver::class)
                ? $app->make(AssetConversionResolver::class)
                : null,
        ));

        $this->app->singleton(Publication\PlacementRecoveryAdapter::class);
        $this->app->tag(Publication\PlacementRecoveryAdapter::class, RestrictionOwner::class);

        $this->app->scoped(PlacementVisibilityService::class, static fn (Application $app): PlacementVisibilityService => new PlacementVisibilityService(
            connection: $app->make(DatabaseManager::class)->connection(),
            assets: $app->make(AssetManager::class),
        ));

        $this->app->scoped(ConfirmPlacements::class, static fn (Application $app): ConfirmPlacements => new ConfirmPlacements(
            placements: $app->make(PlacementRepository::class),
            assets: $app->make(AssetManager::class),
            visibility: $app->make(PlacementVisibilityService::class),
        ));

        $this->app->scoped(PreparePagePlacements::class, static fn (Application $app): PreparePagePlacements => new PreparePagePlacements(
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
        ));

        $this->app->scoped(MediaPicker::class, static fn (Application $app): MediaPicker => new MediaPicker(
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
        ));
        $this->app->scoped(AssetPicker::class, static fn (Application $app): AssetPicker => $app->make(MediaPicker::class));

        PanelContributions::register($this->app, MediaModule::class);
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app->make('view')->addNamespace('flexcms-media', __DIR__.'/../resources/views');
            Blade::component('fx-image', ImageComponent::class);
        }

        if ($this->app->bound(Dispatcher::class)) {
            $this->app->make(Dispatcher::class)->listen(
                AssetRevoked::class,
                PurgeCdnOnAssetRevoked::class,
            );
        }

        if ($this->app->bound('router')) {
            Route::middleware(SiteRoutes::DELIVERY)
                ->get('media/placement/{placement}/v{version}-{fingerprint}.webp', PlacementImageController::class)
                ->whereUuid('placement')
                ->where(['version' => '[1-9][0-9]{0,9}', 'fingerprint' => '[0-9a-f]{32}'])
                ->name('media.placement');

            Route::middleware(SiteRoutes::DELIVERY)
                ->get('media/p/{site}/{shortId}/v{version}-{specHash}/{filename}', [MediaController::class, 'servePublic'])
                ->where(['version' => '[0-9]+', 'specHash' => '[0-9a-f]{16}'])
                ->name('media.public');

            Route::middleware(SiteRoutes::DELIVERY)
                ->get('files/{site}/{filename}', [MediaController::class, 'serveAlias'])
                ->name('media.alias');

            Route::middleware(SiteRoutes::STAFF)
                ->get('media/preview/{file}/v{version}-{fingerprint}.webp', [PlacementImageController::class, 'preview'])
                ->whereUuid('file')
                ->where(['version' => '[1-9][0-9]{0,9}', 'fingerprint' => '[0-9a-f]{32}'])
                ->name('media.preview');

            Route::middleware(SiteRoutes::STAFF)
                ->get('media/s/{site}/{shortId}/v{version}-{specHash}/{filename}', [MediaController::class, 'serveProtected'])
                ->where(['version' => '[0-9]+', 'specHash' => '[0-9a-f]{16}'])
                ->name('media.protected');

            Route::middleware(SiteRoutes::STAFF)
                ->get('media/x/{site}/{shortId}/{filename}', [MediaController::class, 'servePrivate'])
                ->name('media.private');
        }
    }
}
