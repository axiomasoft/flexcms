<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Render\Data\BlockRegistry;

/**
 * Retains compiled BlockRegistry bundles keyed by releaseId so active generations
 * and rollbacks keep rendering and verifying their pinned release views and assets
 * even after the host switches its default active BlockRegistry to a newer build (T11-R1-08).
 */
final class ReleaseStore
{
    /** @var array<string, BlockRegistry> */
    private array $retained = [];

    /** @var array<string, string> */
    private array $invalidated = [];

    public function register(BlockRegistry $registry): void
    {
        $this->retained[$registry->releaseId] = $registry;
    }

    public function invalidate(string $releaseId, string $reason = 'release_invalidated'): void
    {
        $this->invalidated[$releaseId] = $reason;
    }

    public function isInvalidated(string $releaseId): bool
    {
        return isset($this->invalidated[$releaseId]);
    }

    public function invalidationReason(string $releaseId): ?string
    {
        return $this->invalidated[$releaseId] ?? null;
    }

    public function find(string $releaseId, ?BlockRegistry $fallbackActive = null): ?BlockRegistry
    {
        if (isset($this->retained[$releaseId])) {
            return $this->retained[$releaseId];
        }

        if ($fallbackActive !== null && $fallbackActive->releaseId === $releaseId) {
            return $fallbackActive;
        }

        if (app()->bound(BlockRegistry::class)) {
            $bound = app(BlockRegistry::class);
            if ($bound instanceof BlockRegistry && $bound->releaseId === $releaseId) {
                return $bound;
            }
        }

        return null;
    }

    public function forget(string $releaseId): void
    {
        unset($this->retained[$releaseId]);
    }

    public function clear(): void
    {
        $this->retained = [];
        $this->invalidated = [];
    }
}
