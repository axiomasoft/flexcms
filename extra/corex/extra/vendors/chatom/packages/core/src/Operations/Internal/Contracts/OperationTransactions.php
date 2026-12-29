<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Contracts;

use Closure;
use Packman\Attributes\Internal;

/**
 * Connection-scoped transaction port. The argument is already a resolved connection name.
 */
#[Internal]
interface OperationTransactions
{
    /**
     * @template R
     *
     * @param  Closure(): R  $work
     * @return R
     */
    public function transaction(string $connection, Closure $work): mixed;

    /** @param  Closure(): void  $callback */
    public function afterCommitOnConnection(string $connection, Closure $callback): void;

    public function level(string $connection): int;

    /** Roll back leaked levels without touching the caller's existing transaction. */
    public function rollBackTo(string $connection, int $level): void;
}
