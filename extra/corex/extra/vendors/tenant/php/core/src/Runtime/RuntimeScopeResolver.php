<?php

declare(strict_types=1);

namespace Tenant\Runtime;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Enums\ContextKind;

/** A read-only view of the published frame. Pin a namespace only for stores keyed by local IDs. */
#[Api(since: '1.0')]
final readonly class RuntimeScopeResolver implements ContextResolverInterface
{
    public function __construct(
        private TenantRuntime $runtime,
        private ?string $namespace = null,
        private string $centralScope = 'global',
    ) {
        if (! in_array($centralScope, ['global', 'system'], true)) {
            throw new InvalidArgumentException('Central scope must be "global" or "system".');
        }
    }

    public function current(): ScopeRef
    {
        return $this->project($this->runtime->current());
    }

    /** Map an already verified frame with the same namespace policy used by current(). */
    public function project(ContextState $state): ScopeRef
    {
        if ($state->kind === ContextKind::Central) {
            return new ScopeRef($this->centralScope);
        }

        $identity = ($state->context ?? throw new ScopeUnavailableException)->identity;
        if ($this->namespace === null) {
            return new ScopeRef($identity->namespace.':'.$identity->id);
        }

        $normalized = strtolower(trim($identity->id));
        if ($identity->namespace !== $this->namespace || $normalized === '' || in_array($normalized, ['global', 'system'], true)) {
            throw new ScopeUnavailableException('The active identity cannot be represented in this scope.');
        }

        return new ScopeRef($identity->id);
    }
}
