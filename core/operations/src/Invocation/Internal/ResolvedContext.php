<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Internal;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Foundation\Invocation\Data\InvocationMetadata;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final readonly class ResolvedContext implements RequestContext
{
    public function __construct(
        private TenantContext $tenantContext,
        private Principal $authenticatedPrincipal,
        private InvocationMetadata $requestMetadata,
    ) {}

    #[Override]
    public function tenant(): TenantContext
    {
        return $this->tenantContext;
    }

    #[Override]
    public function principal(): Principal
    {
        return $this->authenticatedPrincipal;
    }

    #[Override]
    public function metadata(): InvocationMetadata
    {
        return $this->requestMetadata;
    }
}
