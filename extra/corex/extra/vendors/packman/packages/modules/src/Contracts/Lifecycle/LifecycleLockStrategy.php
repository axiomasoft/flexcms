<?php

declare(strict_types=1);

namespace Packman\Modules\Contracts\Lifecycle;

use Illuminate\Database\Connection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Transaction-scoped concurrency lock strategy acquired before executing module lifecycle state transitions.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface LifecycleLockStrategy
{
    public function acquire(Connection $connection, string $lockKey, string $module): void;
}
