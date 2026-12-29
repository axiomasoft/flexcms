<?php

declare(strict_types=1);

namespace Packman\Modules\PHPStan\Rules\Pooling;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * `SET` mutates session state that transaction pooling hands off to another
 * client after commit. Only `SET LOCAL` inside a transaction is allowed.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NoSetWithoutLocalRule extends AbstractDatabaseCallRule
{
    protected function isViolation(string $sql): bool
    {
        return array_any(
            $this->statements($sql),
            static fn (string $statement): bool => preg_match('/^set\s+(?!local\b)/i', $statement) === 1
                || preg_match('/\b(?:pg_catalog\.)?set_config\s*\([^,]+,[^,]+,\s*(?:false|\'(?:false|f|off|0)\'|0)\s*\)/i', $statement) === 1,
        );
    }

    protected function message(): string
    {
        return 'Session-level SET is forbidden under transaction pooling (B-10 §7.3 п.1) — use SET LOCAL inside a transaction.';
    }

    protected function identifier(): string
    {
        return 'modules.setWithoutLocal';
    }
}
