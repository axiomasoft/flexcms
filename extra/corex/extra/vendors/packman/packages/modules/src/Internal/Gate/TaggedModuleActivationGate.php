<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Gate;

use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

#[Internal]
final readonly class TaggedModuleActivationGate implements ModuleActivationGate
{
    public function __construct(private Application $app) {}

    #[Override]
    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        return $this->configuredDecision($ctx, $module, $edition)
            ?? ModuleActivationDecision::deny('activation_gate_unconfigured');
    }

    /** An absent policy cannot authorize a new activation or revoke an existing one. */
    public function configuredDecision(ContextScopeInterface $ctx, string $module, string $edition): ?ModuleActivationDecision
    {
        $gates = [];

        foreach ($this->app->tagged(ModuleActivationGate::class) as $gate) {
            if ($gate instanceof ModuleActivationGate && $gate !== $this) {
                $gates[] = $gate;
            }
        }

        if ($gates === []) {
            return null;
        }

        foreach ($gates as $gate) {
            $decision = $gate->check($ctx, $module, $edition);

            if (! $decision->allowed) {
                return $decision;
            }
        }

        return ModuleActivationDecision::allow();
    }
}
