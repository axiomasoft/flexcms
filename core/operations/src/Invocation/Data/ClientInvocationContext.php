<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Data;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Operations\Invocation\Contracts\ClientRequestContext;
use Flex\Operations\OperationBus;
use Override;
use Packman\Attributes\Api;

/**
 * Public immutable client invocation context used by thin channel adapters (MCP, CLI)
 * dispatching operations through {@see OperationBus}.
 */
#[Api(since: '2.0')]
final readonly class ClientInvocationContext implements ClientRequestContext
{
    public function __construct(
        private TenantContext $tenantContext,
        private Principal $authenticatedPrincipal,
        private InvocationMetadata $requestMetadata,
        private string $client,
    ) {}

    #[Override]
    public function clientId(): string
    {
        return $this->client;
    }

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
