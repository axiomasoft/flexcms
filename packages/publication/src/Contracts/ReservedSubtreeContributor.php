<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

/**
 * Allows optional modules (e.g. Storefront contributing '/shop') to reserve URL
 * subtrees in publication route compilation without core hardcoding them.
 */
interface ReservedSubtreeContributor
{
    /** @return list<string> */
    public function reservedSubtrees(): array;
}
