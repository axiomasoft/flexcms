<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Chatom\Spaces\Internal\SpaceRegistry;
use Packman\Attributes\Internal;

/**
 * Resolves a physical table name for a (space, base entity) pair by delegating
 * to the space's own table map. A thin seam over SpaceRegistry so callers
 * (migrations, models) need not hold a space instance.
 */
#[Internal]
final readonly class SpaceTableResolver
{
    public function __construct(
        private SpaceRegistry $registry,
    ) {}

    public function table(string $space, string $base): string
    {
        return $this->registry->get($space)->table($base);
    }
}
