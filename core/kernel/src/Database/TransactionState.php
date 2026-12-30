<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use PDO;

final class TransactionState
{
    /** Check existing handles without establishing a new PDO connection. */
    public static function isOpen(ConnectionInterface $connection): bool
    {
        if ($connection->transactionLevel() !== 0) {
            return true;
        }

        $write = method_exists($connection, 'getRawPdo') ? $connection->getRawPdo() : null;
        $read = method_exists($connection, 'getRawReadPdo') ? $connection->getRawReadPdo() : null;

        return ($write instanceof PDO && $write->inTransaction()) || ($read instanceof PDO && $read->inTransaction());
    }
}
