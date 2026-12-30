<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Laravel;

use FlexCMS\Dam\Attachments\Contracts\MediaAttachments;
use FlexCMS\Dam\Attachments\Laravel\SqlMediaAttachments;
use FlexCMS\Dam\Contracts\ConversionDriver;
use FlexCMS\Dam\Contracts\MediaPolicy;
use FlexCMS\Dam\Conversions\Contracts\ConversionOperations;
use FlexCMS\Dam\Conversions\Laravel\ConversionCoordinator;
use FlexCMS\Dam\Files\Contracts\MediaLibrary;
use FlexCMS\Dam\Files\Laravel\SqlMediaLibrary;
use FlexCMS\Dam\Internal\ConversionProfiles;
use FlexCMS\Dam\Internal\DenyMediaPolicy;
use FlexCMS\Dam\Internal\GdThumbnailDriver;
use FlexCMS\Dam\Internal\MediaBlobs;
use FlexCMS\Dam\Internal\MediaModuleReferences;
use FlexCMS\Dam\Internal\MediaOperationStore;
use FlexCMS\Dam\Internal\Support\MediaOptions;
use FlexCMS\Foundation\Context\Contracts\CurrentWorkScope;
use FlexCMS\Foundation\Context\Contracts\DataScopeFactory;
use FlexCMS\Foundation\Context\Contracts\StoredWorkIssuer;
use FlexCMS\Foundation\Context\Contracts\StoredWorkRunner;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Foundation\Contracts\ModuleReferences;
use FlexCMS\Foundation\Foundation\Contracts\ReferenceAdmission;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MediaBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(MediaModuleReferences::class);
        $app->tag(MediaModuleReferences::class, ModuleReferences::class);

        // The conversion driver tag is needed to register drivers now; this one-off read does not cache Options before boot.
        $options = MediaOptions::fromArray((array) $app->make(Repository::class)->get('corex-media', []));

        $app->singleton(MediaOptions::class, static fn (Application $app): MediaOptions => MediaOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-media', []),
        ));
        $app->singleton(MediaPolicy::class, DenyMediaPolicy::class);
        $app->scoped(MediaBlobs::class, static fn (Application $app): MediaBlobs => new MediaBlobs(database: $app->make(VaulterDatabase::class), connections: $app->make(DatabaseManager::class), store: $app->make(BlobStore::class), pins: $app->make(BlobPins::class), tenants: $app->make(TenantContextResolver::class), scopes: $app->make(DataScopeFactory::class)));
        $app->scoped(MediaOperationStore::class, static fn (Application $app): MediaOperationStore => new MediaOperationStore(connection: $app->make(DatabaseManager::class)->connection(), clock: $app->make(ClockInterface::class), blobs: $app->make(MediaBlobs::class),
            contexts: $app->make(TenantContextResolver::class), scopes: $app->make(DataScopeFactory::class),
            current: $app->make(CurrentWorkScope::class), codec: $app->make(DataScopeCodec::class),
            issuer: $app->make(StoredWorkIssuer::class), admission: $app->make(ReferenceAdmission::class), runner: $app->make(StoredWorkRunner::class),
        ));

        if (extension_loaded('gd')) {
            $app->singleton(GdThumbnailDriver::class, static fn (Application $app): ConversionDriver => (new GdThumbnailDriverFactory)->make($app));
            $app->tag(GdThumbnailDriver::class, $options->conversionDriverTag);
        }

        $app->scoped(ConversionProfiles::class, static fn (Application $app): ConversionProfiles => new ConversionProfiles(self::conversionDrivers($app)));
        $app->scoped(ConversionCoordinator::class, static fn (Application $app): ConversionCoordinator => new ConversionCoordinator(connection: $app->make(DatabaseManager::class)->connection(), blobs: $app->make(MediaBlobs::class), profiles: $app->make(ConversionProfiles::class), operations: $app->make(MediaOperationStore::class), options: $app->make(MediaOptions::class), clock: $app->make(ClockInterface::class), exceptions: $app->make(ExceptionHandler::class)));
        $app->scoped(MediaAttachments::class, static fn (Application $app): SqlMediaAttachments => new SqlMediaAttachments(connection: $app->make(DatabaseManager::class)->connection(), policy: $app->make(MediaPolicy::class), clock: $app->make(ClockInterface::class), blobs: $app->make(MediaBlobs::class), operations: $app->make(MediaOperationStore::class), records: $app->make(DataScopeAuthorizer::class)));
        $app->alias(MediaLibrary::class, ConversionOperations::class);
        $app->scoped(MediaLibrary::class, static fn (Application $app): SqlMediaLibrary => new SqlMediaLibrary(connection: $app->make(DatabaseManager::class)->connection(), blobs: $app->make(MediaBlobs::class), policy: $app->make(MediaPolicy::class), operations: $app->make(MediaOperationStore::class), conversions: $app->make(ConversionCoordinator::class), options: $app->make(MediaOptions::class), clock: $app->make(ClockInterface::class)));
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(MediaOptions::class);
    }

    /** @return iterable<ConversionDriver> */
    private static function conversionDrivers(Application $app): iterable
    {
        /** @var iterable<ConversionDriver> $drivers */
        $drivers = $app->tagged($app->make(MediaOptions::class)->conversionDriverTag);

        return $drivers;
    }
}
