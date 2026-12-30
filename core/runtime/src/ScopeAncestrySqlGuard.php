<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Kernel\Scope\ScopeContext;
use LogicException;

final class ScopeAncestrySqlGuard
{
    public function assertAllowed(ScopeContext $context): void
    {
        if ($context->scopeMode->allowsMultiScope()
            && ($context->scopeId === null || ! in_array($context->scopeId, $context->visibleScopeIds, true))) {
            throw new LogicException('A multi-scope SQL frame requires a visibility set containing the active scope.');
        }
    }
}
