<?php

declare(strict_types=1);

namespace Flex\Foundation\Recovery\Contracts;

use Illuminate\Database\ConnectionInterface;

interface RestoreEpochListener
{
    /** Expire work from the previous epoch before the new installation marker commits. */
    public function onRestore(ConnectionInterface $connection, string $installationId): void;
}
