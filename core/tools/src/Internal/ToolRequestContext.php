<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Foundation\Invocation\Data\InvocationMetadata;
use Override;
use Packman\Attributes\Internal;

/** @internal Additive wrapper exposing validated tool metadata to handlers. */
#[Internal]
final readonly class ToolRequestContext implements \FlexCMS\Tools\Contracts\ToolRequestContext
{
    public function __construct(
        private RequestContext $context,
        private ?string $operationKey,
        private string $toolContractHash,
    ) {}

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
        return $this->context->metadata();
    }

    #[Override]
    public function operationKey(): ?string
    {
        return $this->operationKey;
    }

    #[Override]
    public function toolContractHash(): string
    {
        return $this->toolContractHash;
    }
}
