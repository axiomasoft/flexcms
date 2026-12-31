<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Internal;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Contracts\ContextResolver;
use Illuminate\Http\Request;
use Override;
use Packman\Attributes\Internal;

/** @internal Reads trusted state afresh; holds no per-account or per-principal cache. */
#[Internal]
final readonly class TrustedContextResolver implements ContextResolver
{
    public function __construct(
        private TenantContextResolver $tenants,
        private TenancyManager $manager,
        private bool $requirePhysicalTenancy = true,
    ) {}

    #[Override]
    public function resolve(Request $request, Principal $principal, InvocationMetadata $metadata): RequestContext
    {
        try {
            $tenant = $this->tenants->current();
        } catch (CentralContextException) {
            throw new ApiError(errorCode: OperationsErrorCode::ContextRequired, status: 403, message: 'An initialized account context is required.');
        }

        if ($this->requirePhysicalTenancy && ($tenant->isBoxed() || ! $this->manager->initialized()
            || ($this->manager->context() <=> $tenant) !== 0)) {
            throw new ApiError(errorCode: OperationsErrorCode::ContextRequired, status: 403, message: 'An initialized physical account context is required.');
        }

        if ($tenant->account->status !== 'active') {
            throw new ApiError(errorCode: OperationsErrorCode::AccountUnavailable, status: 403, message: 'Account is unavailable.');
        }

        return new ResolvedContext(tenantContext: $tenant, authenticatedPrincipal: $principal, requestMetadata: $metadata);
    }
}
