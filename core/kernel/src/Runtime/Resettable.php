<?php

declare(strict_types=1);

namespace Flex\Kernel\Runtime;

/**
 * Contract for services that hold per-request or per-cycle mutable state inside
 * long-running worker runtimes (Laravel Octane, FrankenPHP, RoadRunner, Swoole).
 *
 * Implementations MUST clear transient request/tenant/cache state without
 * discarding immutable boot-time registrations or configuration.
 */
interface Resettable
{
    public function reset(): void;
}
