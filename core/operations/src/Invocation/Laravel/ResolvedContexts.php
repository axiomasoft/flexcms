<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Laravel;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Invocation\Internal\ResolvedContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Build the engine's request context through its public contract. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ResolvedContexts
{
    public static function make(TenantContext $tenantContext, Principal $authenticatedPrincipal, InvocationMetadata $requestMetadata): RequestContext
    {
        return new ResolvedContext(tenantContext: $tenantContext, authenticatedPrincipal: $authenticatedPrincipal, requestMetadata: $requestMetadata);
    }
}
