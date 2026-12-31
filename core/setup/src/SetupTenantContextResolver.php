<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\TenantContext;

final readonly class SetupTenantContextResolver implements TenantContextResolver
{
    public function __construct(
        private TenantContext $context,
    ) {}

    public function current(): TenantContext
    {
        return $this->context;
    }
}
