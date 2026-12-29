<?php

declare(strict_types=1);

namespace AzGuard\Storage\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Resolves the Laravel database connection name for an AzGuard storage dynamically.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ConnectionResolverInterface
{
    public function connectionName(): string;
}
