<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Storage;

use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Initializes session-scoped transaction context inside an active database transaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TransactionContextInitializer
{
    public function initialize(ConnectionInterface $connection, ?string $panel = null): void;
}
