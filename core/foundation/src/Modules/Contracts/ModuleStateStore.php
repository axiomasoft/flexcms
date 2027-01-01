<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

/**
 * Read-only epoch-versioned view over Packman's `mod_modules` / `mod_lifecycle_log`
 * state merged with always-active composition modules, safe for long-running Octane workers.
 */
interface ModuleStateStore
{
    public function currentEpoch(): int;

    /**
     * Returns module composer name => status ('enabled'|'disabled').
     *
     * @return array<string, string>
     */
    public function activeModules(): array;

    public function statusOf(string $module): string;

    public function isModuleActive(string $module): bool;
}
