<?php

declare(strict_types=1);

namespace Flex\Tenancy\Runtime\Internal;

use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Packman\Attributes\Internal;

/**
 * Adapts the cloud {@see TenancyManager} to the
 * {@see TenantContextResolver} contract: `current()` reads
 * whatever context `TenantRuntimeManager::initialize()` last set, throwing
 * when called outside any initialized tenant.
 */
#[Internal]
final readonly class TenancyManagerContextResolver implements TenantContextResolver
{
    public function __construct(
        private TenancyManager $manager,
    ) {}

    public function current(): TenantContext
    {
        return $this->manager->context() ?? throw new CentralContextException;
    }
}
