<?php

declare(strict_types=1);

namespace CoreX\Chat\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use CoreX\Context\Contracts\TenancyManager;
use Packman\Attributes\Internal;

/**
 * Zero-I/O projection of CoreX's already-initialized tenant identity into Chatom.
 * Never initializes tenancy and never switches connections.
 */
#[Internal]
final readonly class CoreXTenantContextBridge implements TenantContext
{
    public function __construct(private TenancyManager $tenancy) {}

    public function current(): ?TenantKey
    {
        $context = $this->tenancy->context();

        return $context === null ? null : TenantKey::from($context->account->id);
    }
}
