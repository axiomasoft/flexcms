<?php

declare(strict_types=1);

namespace Tenant\Panels;

use Packman\Attributes\Api;
use Packman\Context\Data\ScopeRef;
use Packman\Panels\Builder\Panel;
use Tenant\Data\Context\ContextState;
use Tenant\Panels\Contracts\PanelScopeResolver;
use Tenant\Runtime\RuntimeScopeResolver;

/** Opt in when all panels share the host's runtime key policy. */
#[Api(since: '1.0')]
final readonly class RuntimePanelScopeResolver implements PanelScopeResolver
{
    public function __construct(private RuntimeScopeResolver $scopes) {}

    public function resolve(Panel $panel, ContextState $context): ScopeRef
    {
        return $this->scopes->project($context);
    }
}
