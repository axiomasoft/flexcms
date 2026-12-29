<?php

declare(strict_types=1);

namespace Commerz\Operations\Internal;

use Commerz\Configuration\CommerzOptions;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use LogicException;
use Packman\Attributes\Internal;

/** PostgreSQL transaction-scoped advisory lock guard for sale terms consistency. */
#[Internal]
final readonly class PgSaleTermsGuard implements SaleTermsGuard
{
    /** Fixed 32-bit advisory lock key pair shared across releases. */
    private const int KEY_NAMESPACE = 1129142785; // 0x434D5A01 ('CMZ' + 1)

    private const int KEY_RESOURCE = 1;

    public function __construct(
        private ConnectionResolverInterface $connections,
        private CommerzOptions $options,
        private Transactions $transactions,
    ) {}

    public function shared(): void
    {
        $this->acquire('pg_advisory_xact_lock_shared');
    }

    public function exclusive(): void
    {
        $this->acquire('pg_advisory_xact_lock');
    }

    private function acquire(string $fn): void
    {
        if (! $this->transactions->inTransaction()) {
            throw new LogicException("SaleTermsGuard::{$fn} requires an active database transaction.");
        }

        $connection = $this->connections->connection($this->options->connection);

        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->selectOne(
            "select {$fn}(?, ?)",
            [self::KEY_NAMESPACE, self::KEY_RESOURCE],
            useReadPdo: false,
        );
    }
}
