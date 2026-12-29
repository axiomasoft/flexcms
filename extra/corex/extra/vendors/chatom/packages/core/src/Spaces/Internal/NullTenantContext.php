<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Internal;

/** No tenancy: every request and job runs in the central context. */
#[Internal]
final readonly class NullTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        return null;
    }
}
