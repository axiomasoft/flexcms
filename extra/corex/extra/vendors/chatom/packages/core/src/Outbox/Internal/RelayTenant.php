<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\TenantSnapshot;
use Packman\Attributes\Internal;

/** Verification only. The host must initialize and clear its tenant before entering core. */
#[Internal]
final readonly class RelayTenant
{
    public function __construct(private TenantContext $tenants) {}

    public function current(): ?string
    {
        return $this->tenants->current()?->value;
    }

    public function verify(?string $expected): void
    {
        TenantSnapshot::verify($expected, $this->tenants);
    }

    public static function fingerprint(?string $tenant): string
    {
        return hash('sha256', DeliveryJson::encode($tenant === null ? ['kind' => 'central'] : ['kind' => 'tenant', 'id' => $tenant]));
    }
}
