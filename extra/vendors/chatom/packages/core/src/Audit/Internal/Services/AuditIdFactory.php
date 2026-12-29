<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal\Services;

use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditId;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Mints an audit id from the clock and the process UUID callback, then passes the string to the pure value.
 */
#[Internal]
final readonly class AuditIdFactory implements AuditIds
{
    public function generate(): AuditId
    {
        return new AuditId((string) Str::uuid7());
    }
}
