<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Internal;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Illuminate\Http\Request;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class DenyPrincipalResolver implements PrincipalResolver
{
    #[Override]
    public function resolve(Request $request): ?Principal
    {
        return null;
    }
}
