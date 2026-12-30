<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Internal;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Foundation\Invocation\Data\InvocationMetadata;
use FlexCMS\Operations\Invocation\Contracts\ClientRequestContext;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthenticatedRequestContext implements ClientRequestContext
{
    public function __construct(private RequestContext $context, private string $client, private ?InvocationMetadata $invocation = null) {}

    #[Override]
    public function clientId(): string
    {
        return $this->client;
    }

    #[Override]
    public function tenant(): TenantContext
    {
        return $this->context->tenant();
    }

    #[Override]
    public function principal(): Principal
    {
        return $this->context->principal();
    }

    #[Override]
    public function metadata(): InvocationMetadata
    {
        return $this->invocation ?? $this->context->metadata();
    }
}
