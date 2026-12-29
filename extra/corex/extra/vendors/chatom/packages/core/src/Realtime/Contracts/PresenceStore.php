<?php

declare(strict_types=1);

namespace Chatom\Realtime\Contracts;

use Carbon\CarbonInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Ephemeral, TTL-based store for presence and typing state. Backed by
 * Redis/Cache/Array — never the database.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PresenceStore
{
    public function touch(string $key, int $ttlSeconds): void;

    public function forget(string $key): void;

    public function exists(string $key): bool;

    /**
     * @return array<int, string>
     */
    public function keys(string $pattern): array;

    public function lastTouchedAt(string $key): ?CarbonInterface;
}
