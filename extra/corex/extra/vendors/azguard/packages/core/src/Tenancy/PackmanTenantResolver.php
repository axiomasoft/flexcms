<?php

declare(strict_types=1);

namespace AzGuard\Tenancy;

use AzGuard\Contracts\Tenancy\HostTenantResolver;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\TenantRef;
use Illuminate\Http\Request;
use Packman\Attributes\Api;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Exceptions\ScopeUnavailableException;

/** Read the host's active scope. An unavailable scope must stop the resolver chain. */
#[Api(since: '1.0')]
final readonly class PackmanTenantResolver implements HostTenantResolver
{
    public function __construct(
        private ContextResolverInterface $context,
        private string $tenantType,
    ) {
        IdentityCodec::assertTypeAlias($tenantType);
    }

    public function resolve(Request $request): TenantRef
    {
        return $this->current();
    }

    public function current(): TenantRef
    {
        $id = $this->context->current()?->id();

        if ($id === null || $id === '') {
            throw new ScopeUnavailableException;
        }

        return in_array($id, ['global', 'system'], true)
            ? TenantRef::global()
            : TenantRef::of($this->tenantType, $id);
    }
}
