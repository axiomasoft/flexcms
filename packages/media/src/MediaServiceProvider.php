<?php

declare(strict_types=1);

namespace Flex\Media;

use Flex\Access\Contracts\AccessChecker;
use Flex\Dam\Contracts\AssetConversionResolver;
use Flex\Dam\Contracts\AssetManager;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Contracts\AssetUsageProvider;
use Flex\Dam\Events\AssetRevoked;
use Flex\Media\Delivery\CdnPurgeAdapter;
use Flex\Media\Delivery\HostSignedUrlSigner;
use Flex\Media\Delivery\MediaController;
use Flex\Media\Delivery\MediaSiteContextResolver;
use Flex\Media\Delivery\MediaUrlBuilder;
use Flex\Media\Delivery\NullCdnPurgeAdapter;
use Flex\Media\Delivery\PurgeCdnOnAssetRevoked;
use Flex\Media\Delivery\SiteDirectoryContextResolver;
use Flex\Media\Filament\MediaPanelContribution;
use Flex\Media\Filament\MediaPicker;
use Flex\Media\Publication\ConfirmPlacements;
use Flex\Media\Publication\PlacementVisibilityService;
use Flex\Media\Publication\PreparePagePlacements;
use Flex\Media\Usage\CmsPlacementUsageProvider;
use Flex\Media\Usage\PlacementRepository;
use Flex\Media\View\ImageComponent;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Site\Contracts\SiteDirectory;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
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
        SchemaExtensions::registerProviders($this->app, MediaSchemaSets::class);

        $this->app->singleton(MediaUrlBuilder::class);
        $this->app->singleton(CdnPurgeAdapter::class, NullCdnPurgeAdapter::class);
        $this->app->singleton(PurgeCdnOnAssetRevoked::class);

        $this->app->bind(DirectContentUrlSigner::class, static function (Application $app): HostSignedUrlSigner {
            $config = $app->make(ConfigRepository::class);
            $baseUrl = $config->get('app.url', 'http://localhost');
            $key = $config->get('flexcms.media.signing_key', $config->get('app.key', 'flexcms-media-default-key'));
            $keyStr = is_string($key) && strlen($key) >= 16 ? $key : str_pad(is_string($key) ? $key : '', 32, '0');

            return new HostSignedUrlSigner(
                baseUrl: is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : 'http://localhost',
                signingKey: $keyStr,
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
            $config = $app->make(ConfigRepository::class);
            $instId = $config->get('flexcms.installation_id', '');
            $epoch = $config->get('flexcms.restore_epoch', str_repeat('0', 64));

            return new SiteDirectoryContextResolver(
                sites: $app->make(SiteDirectory::class),
                installationId: is_string($instId) ? $instId : '',
                restoreEpoch: is_string($epoch) && strlen($epoch) === 64 ? $epoch : str_repeat('0', 64),
            );
        });

        $this->app->scoped(MediaController::class, static fn (Application $app): MediaController => new MediaController(
            assets: $app->make(AssetManager::class),
            sites: $app->make(MediaSiteContextResolver::class),
            accessChecker: $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
            conversions: $app->bound(AssetConversionResolver::class)
                ? $app->make(AssetConversionResolver::class)
                : null,
        ));

        $this->app->singleton(Publication\PlacementRecoveryAdapter::class);
        $this->app->bind('flexcms.recovery.media_grants', Publication\PlacementRecoveryAdapter::class);

        $this->app->scoped(PlacementVisibilityService::class, static fn (Application $app): PlacementVisibilityService => new PlacementVisibilityService(
            connection: $app->make(DatabaseManager::class)->connection(),
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
        ));

        $this->app->scoped(ConfirmPlacements::class, static fn (Application $app): ConfirmPlacements => new ConfirmPlacements(
            placements: $app->make(PlacementRepository::class),
        ));

        $this->app->scoped(PreparePagePlacements::class, static fn (Application $app): PreparePagePlacements => new PreparePagePlacements(
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
        ));

        $this->app->scoped(MediaPicker::class, static fn (Application $app): MediaPicker => new MediaPicker(
            assets: $app->make(AssetManager::class),
            placements: $app->make(PlacementRepository::class),
            urls: $app->make(MediaUrlBuilder::class),
        ));
        $this->app->scoped(AssetPicker::class, static fn (Application $app): AssetPicker => $app->make(MediaPicker::class));

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(MediaPanelContribution::contribution());
            });
        }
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
                static function (AssetRevoked $event): void {
                    $container = Container::getInstance();
                    if ($container->bound(PurgeCdnOnAssetRevoked::class)) {
                        $container->make(PurgeCdnOnAssetRevoked::class)->handle($event);
                    }
                },
            );
        }

        if ($this->app->bound('router')) {
            Route::get('media/p/{site}/{shortId}/v{version}-{specHash}/{filename}', [MediaController::class, 'servePublic'])
                ->where(['version' => '[0-9]+', 'specHash' => '[0-9a-f]{16}'])
                ->name('media.public');

            Route::get('files/{site}/{filename}', [MediaController::class, 'serveAlias'])
                ->name('media.alias');

            Route::middleware('web')
                ->get('media/s/{site}/{shortId}/v{version}-{specHash}/{filename}', [MediaController::class, 'serveProtected'])
                ->where(['version' => '[0-9]+', 'specHash' => '[0-9a-f]{16}'])
                ->name('media.protected');

            Route::middleware('web')
                ->get('media/x/{site}/{shortId}/{filename}', [MediaController::class, 'servePrivate'])
                ->name('media.private');
        }
    }
}
