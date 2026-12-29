<?php

declare(strict_types=1);

namespace Chatom\Schema\Contracts;

use Chatom\Schema\Data\SchemaSpace;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The compiled schema space (connection, table prefix, id strategy, table names) that stores a space's rows. An
 * alias resolves to the space that owns its tables; null is the default space. Companion packages use it to place
 * their own models in the right tables without reading core internals.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface SchemaSpaceResolver
{
    public function resolve(?string $spaceId = null): SchemaSpace;
}
