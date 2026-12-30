<?php

declare(strict_types=1);

namespace Vaulter\Media\Attachments;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Filesystem\FilesystemAdapter;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Contracts\Attachments\MediaUrlResolver;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;
use Vaulter\Media\Contracts\Cas\StorageDriver;
use Vaulter\Media\Data\Snapshots\MediaUrlContext;
use Vaulter\Media\Enums\Cas\BlobStatus;

/**
 * Default security-aware {@see MediaUrlResolver}:
 *  - Refuses direct object-store URLs for encrypted, deleted/deleting, or non-intact blobs.
 *  - Supports optional {@see DirectContentUrlSigner}, Flysystem temporary URLs, public disk URLs,
 *    and an optional host-mounted Laravel signed route (`vaulter-media.urls.route_name`).
 */
#[Api(since: '1.0')]
final readonly class DefaultMediaUrlResolver implements MediaUrlResolver
{
    #[Internal]
    public function __construct(
        private StorageDriver $storage,
        private MediaOptions $mediaOptions,
        private ?UrlGenerator $urlGenerator = null,
        private ?DirectContentUrlSigner $directSigner = null,
    ) {}

    public function url(MediaUrlContext $context): ?string
    {
        if (!$this->isServable($context)) {
            return null;
        }

        $ttl = $this->mediaOptions->urls->defaultTemporaryTtlSeconds;

        // Encrypted blobs must never be exposed via direct storage URLs (their stored bytes are ciphertext).
        if ($context->encrypted) {
            return $this->signedRouteUrl($context, (new DateTimeImmutable)->modify('+'.$ttl.' seconds'));
        }

        if ($this->mediaOptions->urls->preferTemporary) {
            $temporary = $this->temporaryUrl($context, (new DateTimeImmutable)->modify('+'.$ttl.' seconds'));
            if ($temporary !== null) {
                return $temporary;
            }
        }

        $filesystem = $this->storage->disk($context->blob->disk);
        if ($filesystem instanceof FilesystemAdapter) {
            $diskConfig = $filesystem->getConfig();
            if (is_string($diskConfig['url'] ?? null) && $diskConfig['url'] !== '') {
                try {
                    $resolved = $filesystem->url($context->blob->storageKey);
                    if ($resolved !== '') {
                        return $resolved;
                    }
                } catch (Throwable) {
                    // Fall through to temporary or signed-route URLs.
                }
            }
        }

        $temporary = $this->temporaryUrl($context, (new DateTimeImmutable)->modify('+'.$ttl.' seconds'));
        if ($temporary !== null) {
            return $temporary;
        }

        return $this->signedRouteUrl($context, (new DateTimeImmutable)->modify('+'.$ttl.' seconds'));
    }

    public function temporaryUrl(MediaUrlContext $context, DateTimeInterface $expiresAt): ?string
    {
        if (!$this->isServable($context)) {
            return null;
        }

        $immutableExpiry = DateTimeImmutable::createFromInterface($expiresAt);

        if ($context->encrypted) {
            return $this->signedRouteUrl($context, $immutableExpiry);
        }

        if ($this->directSigner !== null) {
            $identity = new ImmutableContentIdentity(
                blobId: $context->blob->id,
                scopeKey: $context->blob->scopeKey,
                disk: $context->blob->disk,
                storageKey: $context->blob->storageKey,
                storageVersion: $context->storageVersion,
                sha256: $context->blob->sha256,
                size: $context->blob->sizeBytes,
            );
            $signed = $this->directSigner->sign($identity, $immutableExpiry);

            return $signed->url;
        }

        $driverUrl = $this->storage->temporaryUrl(
            key: $context->blob->storageKey,
            expiresAt: $immutableExpiry,
            disk: $context->blob->disk,
        );

        if ($driverUrl !== null && $driverUrl !== '') {
            return $driverUrl;
        }

        return $this->signedRouteUrl($context, $immutableExpiry);
    }

    private function isServable(MediaUrlContext $context): bool
    {
        if (!$context->blob->intact) {
            return false;
        }

        return !in_array($context->blob->status, [BlobStatus::Deleting, BlobStatus::Deleted], true);
    }

    private function signedRouteUrl(MediaUrlContext $context, DateTimeImmutable $expiresAt): ?string
    {
        $routeName = $this->mediaOptions->urls->routeName;
        if ($routeName === null || $context->attachmentId === null || !$this->urlGenerator instanceof \Illuminate\Routing\UrlGenerator) {
            return null;
        }

        $params = ['attachment' => $context->attachmentId];
        if ($context->conversion !== null && $context->conversion !== '') {
            $params['conversion'] = $context->conversion;
        }

        try {
            $url = $this->urlGenerator->temporarySignedRoute($routeName, $expiresAt, $params);

            return $url !== '' ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }
}
