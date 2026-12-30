<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Runtime\Internal;

use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\Exceptions\CentralContextException;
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
