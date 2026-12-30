<?php

declare(strict_types=1);

namespace Vaulter\Media\Providers;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use Packman\Attributes\Internal;
use Vaulter\Configuration\CompiledOptionsCache;
use Vaulter\Doctor\Checks\ConfigValidCheck;
use Vaulter\Exceptions\Configuration\InvalidConfigurationException;
use Vaulter\Media\Attachments\DefaultMediaUrlResolver;
use Vaulter\Media\Attachments\MediaAttachmentManager;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Media\Cas\BlobStore as CasBlobStore;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Media\Contracts\Conversions\ConversionDriver;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Modules\MissingExtensionException;
use Vaulter\Modules\ModuleBindings;

/**
 * The container wiring of the media module: CAS engine, pins, media library, URL resolver,
 * conversion driver, and boot configuration validation.
 */
#[Internal]
final class BindingsRegistrar implements ModuleBindings
{
    public function register(Application $app): void
    {
        $app->bind(MediaOptions::class, static fn (Container $app): MediaOptions => CompiledOptionsCache::resolve(
            $app,
            'vaulter-media',
            static fn (array $raw): MediaOptions => MediaOptions::fromArray($raw, 'vaulter-media'),
        ));
        $app->bind('vaulter.dedup_scope', static fn (Container $app): string => $app->make(MediaOptions::class)->dedupScope->value);
        $app->when([CasBlobStore::class, Sha256ContentStore::class])->needs(Closure::class)->give(self::keyProvider(...));
        $app->when(MediaAttachmentManager::class)->needs(Closure::class)->give(self::scannerProvider(...));

        // The StorageDriver is the media module's capability, read from `vaulter-media.storage_driver` (MediaModule).
        $app->scoped(ContentStore::class, static function (Container $app): ContentStore {
            $service = $app->make($app->make(MediaOptions::class)->contentStore);
            if (!$service instanceof ContentStore) {
                throw new InvalidConfigurationException('[Vaulter] Configured contentStore binding must implement ContentStore.');
            }

            return $service;
        });
        $app->bind(BlobStore::class, static function (Container $app): BlobStore {
            $service = $app->make($app->make(MediaOptions::class)->blobStore);
            if (!$service instanceof BlobStore) {
                throw new InvalidConfigurationException('[Vaulter] Configured blobStore binding must implement BlobStore.');
            }

            return $service;
        });

        $app->bind(BlobPins::class, BlobPinStore::class);

        $app->bind(DefaultMediaUrlResolver::class, static fn (Container $app): DefaultMediaUrlResolver => new DefaultMediaUrlResolver(
            storage: $app->make(StorageDriver::class),
            mediaOptions: $app->make(MediaOptions::class),
            urlGenerator: self::resolveOptional($app, UrlGenerator::class),
            directSigner: self::resolveOptional($app, DirectContentUrlSigner::class),
        ));

        $app->bind(MediaUrlResolver::class, static function (Container $app): MediaUrlResolver {
            $service = $app->make($app->make(MediaOptions::class)->urls->resolver);
            if (!$service instanceof MediaUrlResolver) {
                throw new InvalidConfigurationException('[Vaulter] Configured media URL resolver must implement MediaUrlResolver.');
            }

            return $service;
        });

        $app->bind(ConversionDriver::class, static function (Container $app): ConversionDriver {
            $service = $app->make($app->make(MediaOptions::class)->conversions->driver);
            if (!$service instanceof ConversionDriver) {
                throw new InvalidConfigurationException('[Vaulter] Configured conversion driver must implement ConversionDriver.');
            }

            return $service;
        });

        $app->bind(MediaLibrary::class, MediaAttachmentManager::class);

        $app->bind('vaulter.config_validator.media', static fn (Container $app): Closure => static function () use ($app): void {
            self::buildOptions($app);
        });
        $app->tag('vaulter.config_validator.media', ConfigValidCheck::TAG);
    }

    public function boot(Application $app): void
    {
        self::buildOptions($app);
    }

    /** @return Closure(): ?KeyManagementPort */
    private static function keyProvider(Container $app): Closure
    {
        // A host can bind the provider after CAS services have been resolved.
        return static fn (): ?KeyManagementPort => $app->bound(KeyManagementPort::class) ? $app->make(KeyManagementPort::class) : null;
    }

    /** @return Closure(): ?ContentScanner */
    private static function scannerProvider(Container $app): Closure
    {
        return static fn (): ?ContentScanner => self::resolveOptional($app, ContentScanner::class);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T> $contract
     * @return T|null
     */
    private static function resolveOptional(Container $app, string $contract): ?object
    {
        try {
            $resolved = $app->make($contract);

            return $resolved instanceof $contract ? $resolved : null;
        } catch (\Throwable $exception) {
            if ($exception instanceof MissingExtensionException || $exception instanceof BindingResolutionException) {
                return null;
            }

            throw $exception;
        }
    }

    private static function buildOptions(Container $app): MediaOptions
    {
        $raw = $app->bound(Repository::class) ? $app->make(Repository::class)->get('vaulter-media', []) : [];

        return MediaOptions::fromArray(is_array($raw) ? $raw : ['__invalid_root' => $raw], 'vaulter-media');
    }
}
