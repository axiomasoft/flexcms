<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Enums;

/**
 * Installation-wide deployment topology (K07, ADR-003).
 * Set globally in bootstrap/cache/flex-topology.php, never per app row.
 */
enum RuntimeTopology: string
{
    case Classic = 'classic';
    case ModularBox = 'modular-box';
    case Distributed = 'distributed';

    public function defaultPmMaxRequests(): int
    {
        return match ($this) {
            self::Classic => 500,
            self::ModularBox, self::Distributed => 1,
        };
    }

    public function allowsOctane(): bool
    {
        return $this === self::Classic;
    }

    public function defaultStrictBackendAffinity(): bool
    {
        return $this === self::Distributed;
    }

    public function defaultSchedulerLockStore(): string
    {
        return match ($this) {
            self::Classic, self::ModularBox => 'database',
            self::Distributed => 'redis_locks',
        };
    }

    public function requiresContextRequestBoundary(): bool
    {
        return $this === self::Distributed;
    }

    public function enablesContextRequestBoundary(): bool
    {
        return $this !== self::Classic;
    }

    public function rendersAllRoutesAsProblem(): bool
    {
        return $this === self::Distributed;
    }
}
