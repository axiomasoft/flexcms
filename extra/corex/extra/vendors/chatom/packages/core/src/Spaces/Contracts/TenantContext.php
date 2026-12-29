<?php

declare(strict_types=1);

namespace Chatom\Spaces\Contracts;

use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The host's tenancy library seen by chatom: which tenant the running request or job belongs to. Chatom uses it in cache
 * and lock keys, realtime channel names, the capture of its queued jobs and doctor/about, nowhere else. Bound by the
 * class-string `chatom.tenancy.context`.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TenantContext
{
    /** The host's already-initialized tenant; null when no tenancy is active. Must not initialize or switch tenancy, nor do I/O. */
    public function current(): ?TenantKey;
}
