<?php

declare(strict_types=1);

namespace Flex\Identity;

use Closure;
use Flex\Foundation\Context\Contracts\NamedWorkPrincipal;
use Flex\Foundation\Context\Data\TenantContext;

/**
 * Host implementation of {@see NamedWorkPrincipal} backed by the explicit
 * service allowlist in {@see StaffWorkPrincipal}.
 */
final readonly class HostNamedWorkPrincipal implements NamedWorkPrincipal
{
    public function __construct(
        private StaffWorkPrincipal $authority,
    ) {}

    public function run(TenantContext $context, string $serviceId, Closure $work): mixed
    {
        return $this->authority->runAsService($serviceId, $work);
    }
}
