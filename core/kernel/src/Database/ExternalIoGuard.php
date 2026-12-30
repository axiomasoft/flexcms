<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final class ExternalIoGuard
{
    public static function assertOutsideTransaction(ConnectionInterface $db, string $sinkName): void
    {
        if (TransactionState::isOpen($db)) {
            throw new RuntimeException(sprintf(
                'S04 violation: external I/O sink "%s" is forbidden inside an open database transaction.',
                $sinkName,
            ));
        }
    }
}
