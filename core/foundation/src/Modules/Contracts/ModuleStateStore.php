<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Monotonic epoch-versioned module state store safe for long-running Octane workers.
 */
interface ModuleStateStore
{
    public function currentEpoch(): int;

    /**
     * Returns module composer name => status ('enabled'|'disabled'|'degraded'|'available').
     *
     * @return array<string, string>
     */
    public function activeModules(): array;

    public function statusOf(string $module): string;

    public function isModuleActive(string $module): bool;

    /**
     * Updates a module's status, increments state_epoch, and returns the new epoch.
     */
    public function setModuleState(string $module, string $status): int;
}
