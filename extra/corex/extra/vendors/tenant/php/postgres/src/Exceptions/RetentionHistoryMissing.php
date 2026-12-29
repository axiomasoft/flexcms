<?php

declare(strict_types=1);

namespace Tenant\Postgres\Exceptions;

use Packman\Attributes\Api;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;

/** Error of the PostgreSQL owner; the reason maps to TenantErrorCode. */
#[Api(since: '1.0')]
final class RetentionHistoryMissing extends ClaimUnavailable
{
    protected const string Reason = 'retention_history_missing';
}
