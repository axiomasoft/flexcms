<?php

declare(strict_types=1);

namespace Flex\Identity\Data;

use AzGuard\Contracts\Tenancy\HostTenantResolver;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Tenancy\ModelTenantDefinition;
use AzGuard\Tenancy\TenantPolicy;
use Flex\Access\Data\RecordContext;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** An opt-in host contract. A panel cannot enable tenant isolation without a resolver and membership check. */
final readonly class AdminTenant
{
    public TenantPolicy $policy;

    /** @var class-string<HostTenantResolver> */
    public string $resolver;

    /**
     * @param  class-string<Model>  $model
     * @param  class-string  $resolver
     * @param  class-string<TenantMembership>  $membership
     */
    public function __construct(string $model, string $resolver, string $membership)
    {
        if (! is_a($resolver, HostTenantResolver::class, true)) {
            throw new InvalidArgumentException('Admin tenancy requires an authoritative host tenant resolver.');
        }
        $this->resolver = $resolver;
        $this->policy = TenantPolicy::required(ModelTenantDefinition::make($model, RecordContext::TENANT_TYPE))
            ->requireMembership($membership);
    }
}
