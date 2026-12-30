<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Laravel;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Foundation\Invocation\Data\InvocationMetadata;
use FlexCMS\Operations\Invocation\Internal\ResolvedContext;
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
