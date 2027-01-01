<?php

declare(strict_types=1);

namespace AzGuard\Panels;

use Packman\Attributes\Api;

/**
 * PostgreSQL application transactions in which a database source may read assignments.
 *
 * @closed
 */
#[Api(since: '1.0')]
enum TransactionReads: string
{
    /** READ COMMITTED, READ WRITE. Hold a shared panel lock against concurrent revocations. */
    case Locked = 'locked';

    /** REPEATABLE READ, READ ONLY. Authorize the data visible in the same immutable primary snapshot. */
    case Snapshot = 'snapshot';

    /** Admit either of the two exact modes, selected from the server transaction state. */
    case LockedOrSnapshot = 'locked_or_snapshot';
}
