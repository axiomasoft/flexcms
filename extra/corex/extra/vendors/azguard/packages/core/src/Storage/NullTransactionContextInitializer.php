<?php

declare(strict_types=1);

namespace AzGuard\Storage;

use AzGuard\Contracts\Storage\TransactionContextInitializer;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Api;

/**
 * Default no-op transaction context initializer.
 */
#[Api(since: '1.0')]
final readonly class NullTransactionContextInitializer implements TransactionContextInitializer
{
    public function initialize(ConnectionInterface $connection, ?string $panel = null): void {}
}
