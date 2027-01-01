<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Lifecycle;

use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Foundation\Modules\ModuleCompositionPolicy;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Registry\ModuleStateReader;
use Packman\Modules\Contracts\Registry\VersionedModuleStateReader;
use Throwable;

/**
 * Read-only adapter exposing Packman's `mod_modules` / `mod_lifecycle_log` state
 * merged with always-active composition modules (`Core` / `Official`).
 */
final readonly class PackmanModuleStateStore implements ModuleStateStore
{
    public function __construct(
        private ModuleStateReader $stateReader,
        private ModuleCompositionPolicy $composition,
        private ?ContextResolverInterface $contextResolver = null,
    ) {}

    public function currentEpoch(): int
    {
        if (! $this->stateReader instanceof VersionedModuleStateReader) {
            return 0;
        }

        try {
            return $this->stateReader->versionFor($this->resolveScope());
        } catch (Throwable) {
            return 0;
        }
    }

    public function activeModules(): array
    {
        $statuses = [];
        foreach ($this->composition->compositionModuleNames() as $name) {
            $statuses[$name] = 'enabled';
        }

        try {
            foreach ($this->stateReader->enabledFor($this->resolveScope()) as $name => $_row) {
                $statuses[$name] = 'enabled';
            }
        } catch (Throwable) {
            // Schema not initialized or DB unavailable: keep composition modules active, extensions fail closed.
        }

        return $statuses;
    }

    public function statusOf(string $module): string
    {
        if ($this->composition->isAlwaysActive($module)) {
            return 'enabled';
        }

        return $this->activeModules()[$module] ?? 'disabled';
    }

    public function isModuleActive(string $module): bool
    {
        return $this->statusOf($module) === 'enabled';
    }

    private function resolveScope(): ContextScopeInterface
    {
        try {
            $current = $this->contextResolver?->current();
            if ($current instanceof ContextScopeInterface) {
                return $current;
            }
        } catch (Throwable) {
            // No tenant context bound (e.g. CLI/unscoped probe).
        }

        return new class implements ContextScopeInterface
        {
            public function id(): string
            {
                return 'default';
            }
        };
    }
}
