<?php

declare(strict_types=1);

namespace FlexCMS\Content\Preview;

use FlexCMS\Content\Contracts\BlockPreviewProvider;

/**
 * Registry of BlockPreviewProviders contributed by optional modules.
 */
final class BlockPreviewRegistry
{
    /** @var list<BlockPreviewProvider> */
    private array $providers = [];

    public function register(BlockPreviewProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    public function for(string $blockType): ?BlockPreviewProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->supports($blockType)) {
                return $provider;
            }
        }

        return null;
    }

    /** @return list<BlockPreviewProvider> */
    public function all(): array
    {
        return $this->providers;
    }
}
