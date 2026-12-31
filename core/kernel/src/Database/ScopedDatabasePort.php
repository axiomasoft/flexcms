<?php

declare(strict_types=1);

namespace Flex\Kernel\Database;

use Flex\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;

/**
 * Product-neutral scoped tenant transaction and connection port.
 */
interface ScopedDatabasePort
{
    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function run(callable $fn): mixed;

    public function isActive(): bool;

    public function scope(): ScopeContext;

    public function connection(): Connection;
}
