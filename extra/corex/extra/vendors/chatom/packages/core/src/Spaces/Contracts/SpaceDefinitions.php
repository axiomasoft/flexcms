<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SpaceDefinitions
{
    public function get(SpaceId $space): Space;

    public function has(SpaceId $space): bool;

    /** @return list<Space> */
    public function all(): array;

    public function default(): Space;
}
