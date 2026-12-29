<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use Override;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;

/** @internal Activation phase view; never exposes RestoreContext and revokes on close. */
#[Internal]
final class ActivationPhaseContext implements PhaseContext
{
    private function __clone() {}

    private readonly PhaseGuard $guard;

    public function __construct(ContextState $state, FacetBindings $facets, bool $available = true)
    {
        $this->guard = new PhaseGuard($state, $facets, $available);
    }

    public function close(): void
    {
        $this->guard->close();
    }

    #[Override]
    public function candidate(): ContextState
    {
        return $this->guard->state();
    }

    #[Override]
    public function require(CapabilityId $id): FacetAccess
    {
        return $this->guard->require($id);
    }
}
