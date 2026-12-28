<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Publication\Contracts\BlockSnapshotProvider;

/**
 * Registry of BlockSnapshotProviders contributed by optional modules.
 */
final class BlockSnapshotRegistry
{
    /** @var list<BlockSnapshotProvider> */
    private array $providers = [];

    public function register(BlockSnapshotProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    public function forBlock(string $blockType): ?BlockSnapshotProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->supportsBlock($blockType)) {
                return $provider;
            }
        }

        return null;
    }

    public function forSource(string $source): ?BlockSnapshotProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->supportsSource($source)) {
                return $provider;
            }
        }

        return null;
    }

    /** @return list<BlockSnapshotProvider> */
    public function all(): array
    {
        return $this->providers;
    }
}
