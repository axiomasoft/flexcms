<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Persistence;

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\KeyShape;
use Packman\Attributes\Internal;

/** Normalizes and validates entity keys against a space's configured id strategy. */
#[Internal]
final readonly class SpaceKeyBinder
{
    public function __construct(
        private SpaceRegistry $spaces,
    ) {}

    public function bind(?string $space, string|int $id): string|int
    {
        return KeyShape::bind($this->spaces->get($space ?? 'default')->idStrategyKey(), $id);
    }

    /** Only PostgreSQL rejects a malformed key instead of matching nothing; other drivers keep answering from the table. */
    public function wellFormed(string $id, ?string $space): bool
    {
        return KeyShape::accepts($this->spaces->get($space ?? 'default')->idStrategyKey(), $id);
    }
}
