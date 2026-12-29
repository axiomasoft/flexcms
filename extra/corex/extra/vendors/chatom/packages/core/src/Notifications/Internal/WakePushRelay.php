<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Queue\ShouldQueue;
use Packman\Attributes\Internal;

/** Optional acceleration. Tenant-aware periodic polling is the recovery mechanism. */
#[Internal]
final class WakePushRelay implements ShouldQueue
{
    use CapturesTenantContext;

    public function __construct(public readonly string $space)
    {
        $this->captureTenantContext();
    }

    public function handle(DeliveryRelay $relay): void
    {
        $this->verifyTenantContext();
        $relay->processSpace(SpaceId::from($this->space), 1);
    }
}
