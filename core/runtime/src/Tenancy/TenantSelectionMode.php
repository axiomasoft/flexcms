<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;

final class TenantSelectionMode
{
    /** @phpstan-assert-if-true =Selection $selection */
    public static function isTenant(mixed $selection): bool
    {
        return $selection instanceof Selection
            && $selection->mode === IsolationMode::Tenant
            && $selection->expectedBinding !== null;
    }
}
