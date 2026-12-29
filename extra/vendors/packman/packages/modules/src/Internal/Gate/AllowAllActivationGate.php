<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Gate;

use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Data\Lifecycle\ModuleActivationDecision;

/**
 * Explicit approval for package-owned fixtures. Applications provide a
 * ModuleActivationGate implementation when new activations are permitted.
 *
 * @internal spec: D10
 */
#[Internal]
final class AllowAllActivationGate implements ModuleActivationGate
{
    public function check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision
    {
        return ModuleActivationDecision::allow();
    }
}
