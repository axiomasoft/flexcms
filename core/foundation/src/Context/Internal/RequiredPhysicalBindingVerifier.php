<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeAuthorityUnavailable;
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
