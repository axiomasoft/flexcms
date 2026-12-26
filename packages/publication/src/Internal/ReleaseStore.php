<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Publication\Cache\PersistentReleaseStore;
use FlexCMS\Render\Data\BlockRegistry;

/**
 * Retains compiled BlockRegistry bundles keyed by releaseId so active generations
 * and rollbacks keep rendering and verifying their pinned release views and assets
 * even after the host switches its default active BlockRegistry to a newer build (T11-R1-08).
 * Backed by PersistentReleaseStore when configured so registries survive PHP-FPM requests.
 */
final class ReleaseStore
{
    /** @var array<string, BlockRegistry> */
    private array $retained = [];

    /** @var array<string, string> */
    private array $invalidated = [];

    public function __construct(
        private readonly ?PersistentReleaseStore $persistent = null,
    ) {}

    public function register(BlockRegistry $registry): void
    {
        $this->retained[$registry->releaseId] = $registry;
        $this->persistent?->register($registry);
    }

    public function invalidate(string $releaseId, string $reason = 'release_invalidated'): void
    {
        $this->invalidated[$releaseId] = $reason;
        $this->persistent?->invalidate($releaseId, $reason);
    }

    public function isInvalidated(string $releaseId): bool
    {
        return isset($this->invalidated[$releaseId])
            || ($this->persistent instanceof PersistentReleaseStore && $this->persistent->isInvalidated($releaseId));
    }

    public function invalidationReason(string $releaseId): ?string
    {
        return $this->invalidated[$releaseId] ?? $this->persistent?->invalidationReason($releaseId);
    }

    public function find(string $releaseId, ?BlockRegistry $fallbackActive = null): ?BlockRegistry
    {
        if (isset($this->retained[$releaseId])) {
            return $this->retained[$releaseId];
        }

        if ($this->persistent instanceof PersistentReleaseStore) {
            $persisted = $this->persistent->find($releaseId);
            if ($persisted instanceof BlockRegistry) {
                $this->retained[$releaseId] = $persisted;

                return $persisted;
            }
        }

        if ($fallbackActive instanceof BlockRegistry && $fallbackActive->releaseId === $releaseId) {
            return $fallbackActive;
        }

        if (app()->bound(BlockRegistry::class)) {
            $bound = app(BlockRegistry::class);
            if ($bound->releaseId === $releaseId) {
                return $bound;
            }
        }

        return null;
    }

    public function forget(string $releaseId): void
    {
        unset($this->retained[$releaseId]);
        $this->persistent?->forget($releaseId);
    }

    public function clear(): void
    {
        $this->retained = [];
        $this->invalidated = [];
        $this->persistent?->clear();
    }
}
