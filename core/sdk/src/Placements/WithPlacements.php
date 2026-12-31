<?php

declare(strict_types=1);

namespace Flex\Sdk\Placements;

/**
 * Opt-in module facet declaring declarative UI placements exported at compile time.
 */
interface WithPlacements
{
    /**
     * @return list<AppPlacementDescriptor>
     */
    public function placements(): array;
}
