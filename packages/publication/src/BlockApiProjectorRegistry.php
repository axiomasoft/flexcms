<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Publication\Contracts\BlockApiProjector;

/**
 * Registry of BlockApiProjectors contributed by optional modules.
 */
final class BlockApiProjectorRegistry
{
    /** @var list<BlockApiProjector> */
    private array $projectors = [];

    public function register(BlockApiProjector $projector): void
    {
        $this->projectors[] = $projector;
    }

    public function forBlock(string $blockType): ?BlockApiProjector
    {
        foreach ($this->projectors as $projector) {
            if ($projector->supportsBlock($blockType)) {
                return $projector;
            }
        }

        return null;
    }

    public function forEntityRef(string $ref): ?BlockApiProjector
    {
        foreach ($this->projectors as $projector) {
            if ($projector->supportsEntityRef($ref)) {
                return $projector;
            }
        }

        return null;
    }

    /** @return list<BlockApiProjector> */
    public function all(): array
    {
        return $this->projectors;
    }
}
