<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Lifecycle;

use FlexCMS\Foundation\Modules\Contracts\ModuleStateStore;

/**
 * In-memory epoch-versioned module state store for tests and offline compilation.
 */
final class InMemoryModuleStateStore implements ModuleStateStore
{
    /** @var array<string, string> */
    private array $statuses;

    private int $epoch;

    /** @param array<string, string> $initialStatuses */
    public function __construct(array $initialStatuses = [], int $initialEpoch = 1)
    {
        $this->statuses = $initialStatuses;
        $this->epoch = $initialEpoch;
    }

    public function currentEpoch(): int
    {
        return $this->epoch;
    }

    public function activeModules(): array
    {
        return $this->statuses;
    }

    public function statusOf(string $module): string
    {
        return $this->statuses[$module] ?? 'disabled';
    }

    public function isModuleActive(string $module): bool
    {
        return ($this->statuses[$module] ?? 'disabled') === 'enabled';
    }

    public function setModuleState(string $module, string $status): int
    {
        $this->statuses[$module] = $status;
        $this->epoch++;

        return $this->epoch;
    }
}
