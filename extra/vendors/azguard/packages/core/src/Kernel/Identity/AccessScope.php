<?php

declare(strict_types=1);

namespace AzGuard\Kernel\Identity;

use Packman\Attributes\Api;

/**
 * Where an assignment applies: a tenant and an assignment scope inside it.
 *
 * The global scope inside a tenant means tenant-wide; it never equals the global tenant.
 */
#[Api(since: '1.0')]
final readonly class AccessScope
{
    private function __construct(
        public TenantRef $tenant,
        public AssignmentScopeRef $context,
    ) {}

    public static function in(TenantRef $tenant, ?AssignmentScopeRef $context = null): self
    {
        $resolvedContext = $context ?? AssignmentScopeRef::global();

        if ($tenant->isGlobal() && $resolvedContext->isGlobal()) {
            /** @var self|null $global */
            static $global = null;

            return $global ??= new self(TenantRef::global(), AssignmentScopeRef::global());
        }

        return new self($tenant, $resolvedContext);
    }

    public function equals(self $other): bool
    {
        return $this === $other || ($this->tenant->equals($other->tenant) && $this->context->equals($other->context));
    }
}
