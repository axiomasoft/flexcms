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
use Flex\Dam\Internal\Support\MediaConfigSection;
use Flex\Dam\Internal\Support\MediaOptions;
use Flex\Dam\Internal\Support\ProcessingSection;
use Flex\Dam\Internal\Support\ScannerSection;
use Flex\Dam\Internal\Support\ThumbnailSection;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MediaBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(MediaModuleReferences::class);
        $app->tag(MediaModuleReferences::class, ModuleReferences::class);

        Configuration::register($app, new MediaConfigSection, new ScannerSection, new ProcessingSection, new ThumbnailSection);
        $options = $app->make(MediaOptions::class);

        $app->singleton(MediaPolicy::class, DenyMediaPolicy::class);
        $app->scoped(MediaBlobs::class);
        $app->scoped(MediaOperationStore::class);

        if (extension_loaded('gd')) {
            $app->singleton(GdThumbnailDriver::class);
            $app->tag(GdThumbnailDriver::class, $options->conversionDriverTag);
        }

        $app->scoped(ConversionProfiles::class, static fn (Application $app): ConversionProfiles => new ConversionProfiles(self::conversionDrivers($app)));
        $app->scoped(ConversionCoordinator::class, static fn (Application $app): ConversionCoordinator => new ConversionCoordinator(connection: $app->make(DatabaseManager::class)->connection(), blobs: $app->make(MediaBlobs::class), profiles: $app->make(ConversionProfiles::class), operations: $app->make(MediaOperationStore::class), options: $app->make(MediaOptions::class), clock: $app->make(ClockInterface::class), exceptions: $app->make(ExceptionHandler::class)));
        $app->scoped(SqlMediaAttachments::class);
        $app->alias(SqlMediaAttachments::class, MediaAttachments::class);
        $app->alias(MediaLibrary::class, ConversionOperations::class);
        $app->scoped(SqlMediaLibrary::class);
        $app->alias(SqlMediaLibrary::class, MediaLibrary::class);
    }

    #[Override]
    public function boot(Application $app): void {}

    /** @return iterable<ConversionDriver> */
    private static function conversionDrivers(Application $app): iterable
    {
        /** @var iterable<ConversionDriver> $drivers */
        $drivers = $app->tagged($app->make(MediaOptions::class)->conversionDriverTag);

        return $drivers;
    }
}
