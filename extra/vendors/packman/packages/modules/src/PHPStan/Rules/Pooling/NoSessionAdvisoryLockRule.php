<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Pooling;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Session-level advisory locks outlive the transaction and remain held on
 * another pool client. Only transaction-scoped `*_xact_*` locks are allowed.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NoSessionAdvisoryLockRule extends AbstractDatabaseCallRule
{
    protected function isViolation(string $sql): bool
    {
        return preg_match('/\bpg_(try_)?advisory_(lock|unlock)(_shared|_all)?\s*\(/i', $sql) === 1;
    }

    protected function message(): string
    {
        return 'Session-level pg_advisory_lock/unlock is forbidden under transaction pooling (B-10 §7.3 п.3) — use pg_advisory_xact_lock.';
    }

    protected function identifier(): string
    {
        return 'modules.sessionAdvisoryLock';
    }
}
