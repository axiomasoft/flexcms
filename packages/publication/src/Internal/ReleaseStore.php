<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Support\BoundedCache;
use Flex\Publication\Cache\PersistentReleaseStore;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Release\BlockReleases;

/**
 * Retains compiled BlockRegistry bundles keyed by releaseId so active generations
 * and rollbacks keep rendering and verifying their pinned release views and assets
 * even after the host switches its default active BlockRegistry to a newer build (T11-R1-08).
 * Backed by PersistentReleaseStore when configured so registries survive PHP-FPM requests.
 */
final class ReleaseStore implements Resettable
{
    /** @var BoundedCache<string, BlockRegistry> */
    private BoundedCache $retained;

    /** @var BoundedCache<string, string> */
    private BoundedCache $invalidated;

    public function __construct(
        private readonly ?PersistentReleaseStore $persistent = null,
        int $maxRetained = 64,
        int $maxInvalidated = 256,
    ) {
        $this->retained = new BoundedCache($maxRetained);
        $this->invalidated = new BoundedCache($maxInvalidated);
    }

    public function register(BlockRegistry $registry): void
    {
        $this->retained->put($registry->releaseId, $registry);
        $this->persistent?->register($registry);
    }

    public function invalidate(string $releaseId, string $reason = 'release_invalidated'): void
    {
        $this->invalidated->put($releaseId, $reason);
        $this->persistent?->invalidate($releaseId, $reason);
    }

    public function isInvalidated(string $releaseId): bool
    {
        return $this->invalidated->has($releaseId)
            || ($this->persistent instanceof PersistentReleaseStore && $this->persistent->isInvalidated($releaseId));
    }

    public function invalidationReason(string $releaseId): ?string
    {
        return $this->invalidated->get($releaseId) ?? $this->persistent?->invalidationReason($releaseId);
    }

    public function find(string $releaseId, ?BlockRegistry $fallbackActive = null): ?BlockRegistry
    {
        $inMemory = $this->retained->get($releaseId);
        if ($inMemory instanceof BlockRegistry) {
            return $inMemory;
        }

        if ($this->persistent instanceof PersistentReleaseStore) {
            $persisted = $this->persistent->find($releaseId);
            if ($persisted instanceof BlockRegistry) {
                $this->retained->put($releaseId, $persisted);

                return $persisted;
            }
        }

        if ($fallbackActive instanceof BlockRegistry && $fallbackActive->releaseId === $releaseId) {
            return $fallbackActive;
        }

        if (BlockReleases::isAvailable(app())) {
            $bound = app(BlockRegistry::class);
            if ($bound->releaseId === $releaseId) {
                return $bound;
            }
            if (app()->bound(BlockReleases::class)) {
                $loaded = app(BlockReleases::class)->loadRelease($releaseId);
                if ($loaded instanceof BlockRegistry) {
                    $this->retained->put($releaseId, $loaded);

                    return $loaded;
                }
            }
        }

        return null;
    }

    public function forget(string $releaseId): void
    {
        $this->retained->forget($releaseId);
        $this->persistent?->forget($releaseId);
    }

    public function clear(): void
    {
        $this->retained->clear();
        $this->invalidated->clear();
        $this->persistent?->clear();
    }

    public function reset(): void
    {
        $this->retained->clear();
        $this->invalidated->clear();
        $this->persistent?->reset();
    }
}
