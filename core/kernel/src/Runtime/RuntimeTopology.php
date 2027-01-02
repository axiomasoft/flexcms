<?php

declare(strict_types=1);

namespace Flex\Kernel\Runtime;

/**
 * Installation-wide local deployment topology (ADR-013).
 */
enum RuntimeTopology: string
{
    case Classic = 'classic';
    case ModularBox = 'modular-box';

    public function defaultPmMaxRequests(): int
    {
        return match ($this) {
            self::Classic => 500,
            self::ModularBox => 1,
        };
    }

    public function allowsOctane(): bool
    {
        return $this === self::Classic;
    }

    public function defaultStrictBackendAffinity(): bool
    {
        return false;
    }

    public function defaultSchedulerLockStore(): string
    {
        return 'database';
    }

    public function requiresContextRequestBoundary(): bool
    {
        return false;
    }

    public function enablesContextRequestBoundary(): bool
    {
        return $this !== self::Classic;
    }

    public function rendersAllRoutesAsProblem(): bool
    {
        return false;
    }
}
