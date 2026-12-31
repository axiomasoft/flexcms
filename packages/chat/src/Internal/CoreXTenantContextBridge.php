<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use Packman\Attributes\Internal;

/**
 * Zero-I/O projection of CoreX's tenant identity into Chatom.
 */
#[Internal]
final readonly class CoreXTenantContextBridge implements TenantContext
{
    public function __construct(private TenancyManager $tenancy) {}

    public function current(): ?TenantKey
    {
        $context = $this->tenancy->context();

        return $context instanceof \FlexCMS\Foundation\Context\Data\TenantContext ? TenantKey::from($context->account->id) : null;
    }
}
