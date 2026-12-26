<?php

declare(strict_types=1);

namespace FlexCMS\Render;

use FlexCMS\Render\Contracts\BlockDataSource;

/**
 * Registry of block data sources contributed by installed modules.
 */
final class BlockDataSourceRegistry
{
    /** @var array<string, BlockDataSource> */
    private array $sources = [];

    public function register(BlockDataSource $source): void
    {
        $this->sources[$source->blockType()] = $source;
    }

    public function get(string $blockType): ?BlockDataSource
    {
        return $this->sources[$blockType] ?? null;
    }

    /** @return array<string, BlockDataSource> */
    public function all(): array
    {
        return $this->sources;
    }
}
