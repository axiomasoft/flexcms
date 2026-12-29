<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Container\Container;
use Packman\Attributes\Internal;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Enums\ContextKind;
use Tenant\Laravel\Internal\Runtime\ActiveScopeResolver;

/** @internal Scoped container invalidation. Runtime alone owns the generation. */
#[Internal]
final readonly class ScopeGenerationFacility implements Facility
{
    public function __construct(private Container $container) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        ActiveScopeResolver::clear($this->container);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->container->forgetScopedInstances();
        if ($context->candidate()->kind === ContextKind::Active) {
            $scope = ResourceScopeAccess::tryFromPhase($context);
            if ($scope !== null) {
                ActiveScopeResolver::stage($this->container, $context->candidate(), $scope);
            }
        }
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        ActiveScopeResolver::clear($this->container);
        $this->container->forgetScopedInstances();
        if ($context->previous()->kind === ContextKind::Active) {
            $scope = ResourceScopeAccess::tryFromRestore($context);
            if ($scope !== null) {
                ActiveScopeResolver::stage($this->container, $context->previous(), $scope);
            }
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void {}
}
