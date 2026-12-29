<?php

declare(strict_types=1);

namespace Chatom\Documents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One step of a node's version history: upgrades the `data` of version from() to version from() + 1. Instantiated with
 * `new` (no container, no constructor arguments); pure and deterministic, because the same chain runs lazily on read,
 * on edit and in `chatom:nodes:upgrade`.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NodeUpgrader
{
    public function from(): int;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upgrade(array $data): array;
}
