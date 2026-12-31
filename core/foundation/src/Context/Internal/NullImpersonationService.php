<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Flex\Foundation\Context\Contracts\ImpersonationService;
use Flex\Foundation\Context\Data\ImpersonationState;
use LogicException;
use Override;
use Packman\Attributes\Internal;

/**
 * Boxed-install default: impersonation does not exist there. `stop()`/`active()`/
 * `state()` are safe no-ops so ambient callers (CurrentActor) never branch
 * on the install profile; `start()` throws — there is no grant to claim.
 *
 * @internal
 */
#[Internal]
final class NullImpersonationService implements ImpersonationService
{
    #[Override]
    public function start(string $grantId, string $staffIdentityId): void
    {
        throw new LogicException('Impersonation is not available on a boxed install (no root_impersonation_grants).');
    }

    #[Override]
    public function stop(): void
    {
        // no-op — nothing was ever active.
    }

    #[Override]
    public function active(): ?string
    {
        return null;
    }

    #[Override]
    public function state(): ?ImpersonationState
    {
        return null;
    }
}
