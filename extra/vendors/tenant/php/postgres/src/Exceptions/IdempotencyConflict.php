<?php

declare(strict_types=1);

namespace Tenant\Postgres\Exceptions;

use Packman\Attributes\Api;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;

/** Error of the PostgreSQL owner; the reason maps to TenantErrorCode. */
#[Api(since: '1.0')]
final class IdempotencyConflict extends ClaimConflict {}
