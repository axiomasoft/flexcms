<?php

declare(strict_types=1);

namespace Commerz\Operations\Contracts;

use Packman\Attributes\Api;

/**
 * Transaction-scoped advisory guard coordinating sale terms readers (quote/confirm) and writers
 * (prices, catalog, shipping methods/points, channel status) on PostgreSQL.
 */
#[Api(since: '0.1')]
interface SaleTermsGuard
{
    /** Acquires a shared transaction-scoped lock before reading sale terms. */
    public function shared(): void;

    /** Acquires an exclusive transaction-scoped lock before mutating sale term sources. */
    public function exclusive(): void;
}
