<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Illuminate\Http\Request;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class IdentityFixture implements Principal, PrincipalResolver
{
    public bool $authenticated = true;

    public function principalType(): PrincipalType
    {
        return PrincipalType::User;
    }

    public function principalId(): string
    {
        return 'trusted-user';
    }

    public function resolve(Request $request): ?Principal
    {
        return $this->authenticated ? $this : null;
    }
}
