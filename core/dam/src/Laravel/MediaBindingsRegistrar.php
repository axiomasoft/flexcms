<?php

declare(strict_types=1);

namespace Flex\Dam\Laravel;

use Flex\Dam\Attachments\Contracts\MediaAttachments;
use Flex\Dam\Attachments\Laravel\SqlMediaAttachments;
use Flex\Dam\Contracts\ConversionDriver;
use Flex\Dam\Contracts\MediaPolicy;
use Flex\Dam\Conversions\Contracts\ConversionOperations;
use Flex\Dam\Conversions\Laravel\ConversionCoordinator;
use Flex\Dam\Files\Contracts\MediaLibrary;
use Flex\Dam\Files\Laravel\SqlMediaLibrary;
use Flex\Dam\Internal\ConversionProfiles;
use Flex\Dam\Internal\DenyMediaPolicy;
use Flex\Dam\Internal\GdThumbnailDriver;
use Flex\Dam\Internal\MediaBlobs;
use Flex\Dam\Internal\MediaModuleReferences;
use Flex\Dam\Internal\MediaOperationStore;
use Flex\Dam\Internal\Support\MediaOptions;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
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
