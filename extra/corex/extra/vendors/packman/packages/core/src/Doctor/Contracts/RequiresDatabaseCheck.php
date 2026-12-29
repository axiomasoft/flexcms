<?php

declare(strict_types=1);

namespace Packman\Doctor\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional capability interface for {@see DoctorCheck} implementations declaring whether
 * they depend on database connectivity and should cascade-skip after a connection failure.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface RequiresDatabaseCheck
{
    public function requiresDatabase(): bool;
}
