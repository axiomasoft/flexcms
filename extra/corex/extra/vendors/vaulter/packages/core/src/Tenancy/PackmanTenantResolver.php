<?php

declare(strict_types=1);

namespace Vaulter\Tenancy;

use Packman\Attributes\Api;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Contracts\Tenancy\HostTenantResolver;

/** Reads the host's current database key without opening or switching a tenant. */
#[Api]
final readonly class PackmanTenantResolver implements HostTenantResolver
{
    public function __construct(private ContextResolverInterface $context) {}

    public function current(): ?string
    {
        $id = $this->context->current()?->id();
        if ($id === null || $id === '') {
            throw new ScopeUnavailableException;
        }

        return in_array($id, ['global', 'system'], true) ? null : $id;
    }
}
