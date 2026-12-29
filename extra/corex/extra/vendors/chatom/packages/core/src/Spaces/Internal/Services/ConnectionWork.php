<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Services;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

/** Execute local atomic work on an already resolved owner connection, preserving its retry budget. */
#[Internal]
final class ConnectionWork
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(ConnectionInterface $connection, Closure $work, int $attempts = 1): mixed
    {
        return $connection->transaction($work, $attempts);
    }
}
