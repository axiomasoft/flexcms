<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Internal;

use FlexCMS\Foundation\Context\Contracts\PhysicalBindingVerifier;
use FlexCMS\Foundation\Context\Data\PhysicalBinding;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\Exceptions\ScopeAuthorityUnavailable;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RequiredPhysicalBindingVerifier implements PhysicalBindingVerifier
{
    public function verify(PhysicalBinding $binding, TenantContext $context, ConnectionInterface $connection): void
    {
        throw new ScopeAuthorityUnavailable('The host must bind a physical owner verifier for scoped work.');
    }
}
