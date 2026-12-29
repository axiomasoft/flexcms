<?php

declare(strict_types=1);

namespace Vaulter\Modules;

use Closure;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use ReflectionProperty;
use Vaulter\Kernel;
use Vaulter\Security\ProductionInvariants;

/**
 * Preserves host-registered SPI container bindings across Vaulter module registration/boot
 * and bridges container-tagged host extensions into Vaulter slots and registries.
 */
#[Internal]
final class HostSpiBridge
{
    /** @var array<class-string, true> */
    private array $preservedContracts = [];

    /**
     * @var array<class-string, array{
     *     kind: 'binding',
     *     concrete: Closure(LaravelContainer, array<int|string, mixed>): mixed,
     *     shared: bool,
     *     scoped: bool,
     *     hasCachedInstance: bool,
     *     cachedInstance: mixed
     * }|array{
     *     kind: 'instance',
     *     instance: mixed
     * }|array{
     *     kind: 'alias',
     *     aliasTarget: string
     * }>
     */
    private array $capturedBindings = [];

    /** @var array<class-string, true> */
    private array $capturedContracts = [];

    /** @var array<class-string, Closure(LaravelContainer, array<int|string, mixed>): mixed> */
    private array $wrappedConcretes = [];

    /** @var array<class-string, string> */
    private array $taggedSlots = [];

    /** @var array<class-string, string> */
    private array $tagAliases = [];

    /** @var list<Closure(Application): void> */
    private array $afterRestoreHooks = [];

    private int $hostTaggedSequence = 0;

    public static function of(Container $app): self
    {
        $app->singletonIf(self::class);

        return $app->make(self::class);
    }

    /** @param list<class-string> $contracts */
    public function preserveContracts(array $contracts): void
    {
        foreach ($contracts as $contract) {
            $this->preservedContracts[$contract] = true;
        }
    }

    /** @param array<class-string, string> $slots */
    public function registerTaggedSlots(array $slots): void
    {
        foreach ($slots as $slot => $moduleId) {
            $this->taggedSlots[$slot] = $moduleId;
        }
    }

    /** @param array<class-string, string> $aliases */
    public function registerTagAliases(array $aliases): void
    {
        foreach ($aliases as $sourceTag => $targetTag) {
            $this->tagAliases[$sourceTag] = $targetTag;
        }
    }

    /** @param Closure(Application): void $hook */
    public function afterRestore(Closure $hook): void
    {
        $this->afterRestoreHooks[] = $hook;
    }

    /**
     * Captures host bindings/instances/aliases for every registered SPI contract once,
     * before Vaulter module registrars and capability providers bind defaults.
     */
    public function captureBindings(Application $app): void
    {
        if (!$app instanceof LaravelContainer) {
            return;
        }

        foreach (array_keys($this->preservedContracts) as $contract) {
            if (isset($this->capturedContracts[$contract])) {
                continue;
            }

            $this->capturedContracts[$contract] = true;
            $snapshot = self::inspectBinding($app, $contract);

            if ($snapshot !== null) {
                $this->capturedBindings[$contract] = $snapshot;
            }
        }
    }

    /**
     * Restores captured host bindings whenever a Vaulter registrar overwrote them,
     * preserving exact singleton/scoped/transient lifetimes and pre-resolved shared instances,
     * then executes post-restore composition hooks.
     */
    public function restoreBindings(Application $app): void
    {
        if ($app instanceof LaravelContainer) {
            $bindings = $app->getBindings();
            $instances = self::containerInstances($app);

            foreach ($this->capturedBindings as $contract => $entry) {
                $currentBinding = $bindings[$contract] ?? null;
                $currentConcrete = is_array($currentBinding) ? ($currentBinding['concrete'] ?? null) : null;

                if (isset($this->wrappedConcretes[$contract]) && $currentConcrete === $this->wrappedConcretes[$contract]) {
                    continue;
                }

                if ($entry['kind'] === 'binding') {
                    if ($currentConcrete === $entry['concrete']) {
                        continue;
                    }

                    if ($entry['scoped']) {
                        $app->scoped($contract, $entry['concrete']);
                    } else {
                        $app->bind($contract, $entry['concrete'], $entry['shared']);
                    }

                    if ($entry['hasCachedInstance']) {
                        self::writeCachedInstance($app, $contract, $entry['cachedInstance']);
                    }
                } elseif ($entry['kind'] === 'instance') {
                    if (!isset($bindings[$contract]) && array_key_exists($contract, $instances) && $instances[$contract] === $entry['instance']) {
                        continue;
                    }

                    $app->instance($contract, $entry['instance']);
                } else {
                    if (!isset($bindings[$contract]) && !array_key_exists($contract, $instances) && $app->isAlias($contract) && $app->getAlias($contract) === $entry['aliasTarget']) {
                        continue;
                    }

                    $app->alias($entry['aliasTarget'], $contract);
                }
            }
        }

        foreach ($this->afterRestoreHooks as $hook) {
            $hook($app);
        }
    }

    /** @param class-string $contract */
    public function isWrapped(Application $app, string $contract): bool
    {
        if (!$app instanceof LaravelContainer || !isset($this->wrappedConcretes[$contract])) {
            return false;
        }

        $binding = $app->getBindings()[$contract] ?? null;

        return is_array($binding) && ($binding['concrete'] ?? null) === $this->wrappedConcretes[$contract];
    }

    /**
     * @param class-string                                               $contract
     * @param Closure(LaravelContainer, array<int|string, mixed>): mixed $wrapped
     */
    public function recordWrappedConcrete(string $contract, Closure $wrapped): void
    {
        $this->wrappedConcretes[$contract] = $wrapped;
    }

    /**
     * Copies container abstracts tagged under interface class names to Vaulter's named registry tags.
     */
    public function bridgeTagAliases(Application $app): void
    {
        if (!$app instanceof LaravelContainer) {
            return;
        }

        foreach ($this->tagAliases as $sourceTag => $targetTag) {
            $existing = array_fill_keys(self::readTaggedAbstracts($app, $targetTag), true);

            foreach (self::readTaggedAbstracts($app, $sourceTag) as $abstract) {
                if (isset($existing[$abstract])) {
                    continue;
                }

                $app->tag([$abstract], $targetTag);
                $existing[$abstract] = true;
            }
        }
    }

    /**
     * Appends host container-tagged abstracts as slot contributions on active modules without
     * deduplicating distinct bindings that share the same implementation class.
     */
    public function enrichCompiledModules(Application $app, CompiledModules $compiled): CompiledModules
    {
        if (!$app instanceof LaravelContainer || $this->taggedSlots === []) {
            return $compiled;
        }

        $contributions = $compiled->contributions;
        $added = false;

        foreach ($this->taggedSlots as $slot => $moduleId) {
            if (!$compiled->isActive($moduleId)) {
                continue;
            }

            $existing = [];
            foreach ($contributions[$slot] ?? [] as $contribution) {
                $existing[$contribution->implementation] = true;
            }

            foreach (self::readTaggedAbstracts($app, $slot) as $abstract) {
                if (isset($existing[$abstract])) {
                    continue;
                }

                /** @var class-string $implementation */
                $implementation = $abstract;
                $contributions[$slot][] = new SlotContribution(
                    slot: $slot,
                    id: $moduleId.'.host-tagged.'.(++$this->hostTaggedSequence),
                    module: $moduleId,
                    implementation: $implementation,
                );
                $existing[$abstract] = true;
                $added = true;
            }
        }

        if (!$added) {
            return $compiled;
        }

        return new CompiledModules(
            modules: $compiled->modules,
            capabilities: $compiled->capabilities,
            providers: $compiled->providers,
            slots: $compiled->slots,
            contributions: $contributions,
            configs: $compiled->configs,
            routes: $compiled->routes,
            translations: $compiled->translations,
            commands: $compiled->commands,
            listeners: $compiled->listeners,
            schedules: $compiled->schedules,
            routeMiddleware: $compiled->routeMiddleware,
            bindings: $compiled->bindings,
            events: $compiled->events,
            problems: $compiled->problems,
            operations: $compiled->operations,
            schemaPaths: $compiled->schemaPaths,
            fingerprint: $compiled->fingerprint,
        );
    }

    /**
     * Bridges slot tags added after initial module compilation without flushing unrelated scoped services.
     */
    public function bridgeLateTaggedSlots(Application $app, CompiledModules $compiled): void
    {
        if (!$app instanceof LaravelContainer) {
            return;
        }

        $enriched = $this->enrichCompiledModules($app, $compiled);

        if ($enriched === $compiled) {
            return;
        }

        $app->instance(CompiledModules::class, $enriched);
        $app->forgetInstance(Kernel::class);
        $app->forgetInstance(ProductionInvariants::class);
    }

    /**
     * Inspects a single container binding/instance/alias without resolving or mutating the container.
     *
     * @return array{
     *     kind: 'binding',
     *     concrete: Closure(LaravelContainer, array<int|string, mixed>): mixed,
     *     shared: bool,
     *     scoped: bool,
     *     hasCachedInstance: bool,
     *     cachedInstance: mixed
     * }|array{
     *     kind: 'instance',
     *     instance: mixed
     * }|array{
     *     kind: 'alias',
     *     aliasTarget: string
     * }|null
     */
    public static function inspectBinding(LaravelContainer $app, string $contract): ?array
    {
        $bindings = $app->getBindings();
        $instances = self::containerInstances($app);
        $binding = $bindings[$contract] ?? null;

        if (is_array($binding) && ($binding['concrete'] ?? null) instanceof Closure) {
            /** @var Closure(LaravelContainer, array<int|string, mixed>): mixed $concrete */
            $concrete = $binding['concrete'];
            $shared = ($binding['shared'] ?? false) === true;
            $cached = $shared && array_key_exists($contract, $instances);

            return [
                'kind' => 'binding',
                'concrete' => $concrete,
                'shared' => $shared,
                'scoped' => in_array($contract, self::containerScopedInstances($app), true),
                'hasCachedInstance' => $cached,
                'cachedInstance' => $cached ? $instances[$contract] : null,
            ];
        }

        if (array_key_exists($contract, $instances)) {
            return [
                'kind' => 'instance',
                'instance' => $instances[$contract],
            ];
        }

        if ($app->isAlias($contract)) {
            return [
                'kind' => 'alias',
                'aliasTarget' => $app->getAlias($contract),
            ];
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function containerInstances(LaravelContainer $app): array
    {
        $value = (new ReflectionProperty(LaravelContainer::class, 'instances'))->getValue($app);

        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<string> */
    private static function containerScopedInstances(LaravelContainer $app): array
    {
        $value = (new ReflectionProperty(LaravelContainer::class, 'scopedInstances'))->getValue($app);

        if (!is_array($value)) {
            return [];
        }

        $scoped = [];
        foreach ($value as $abstract) {
            if (is_string($abstract)) {
                $scoped[] = $abstract;
            }
        }

        return $scoped;
    }

    /** @return list<string> */
    private static function readTaggedAbstracts(LaravelContainer $app, string $tag): array
    {
        $tags = (new ReflectionProperty(LaravelContainer::class, 'tags'))->getValue($app);

        if (!is_array($tags) || !isset($tags[$tag]) || !is_array($tags[$tag])) {
            return [];
        }

        $abstracts = [];
        foreach ($tags[$tag] as $abstract) {
            if (is_string($abstract) && $abstract !== '') {
                $abstracts[] = $abstract;
            }
        }

        return $abstracts;
    }

    private static function writeCachedInstance(LaravelContainer $app, string $abstract, mixed $value): void
    {
        $property = new ReflectionProperty(LaravelContainer::class, 'instances');
        $instances = $property->getValue($app);

        if (!is_array($instances)) {
            return;
        }

        $instances[$abstract] = $value;
        $property->setValue($app, $instances);
    }
}
