<?php

declare(strict_types=1);

namespace Packman\Plugins\Internal\Graph;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Packman\Plugins\Exceptions\Registry\RegistryFrozenException;
use Packman\Plugins\Internal\Contributions\FrozenContributions;

/** Collects built-in plugin classes until compilation, then freezes. */
#[Internal]
final class PluginCatalog
{
    /** @var array<class-string<ExtensionPlugin>, true> */
    private array $builtIn = [];

    /** @var array<string, true> */
    private array $seenTaggedPluginKeys = [];

    /** @var array<class-string<PluginActivationGate>, true> */
    private array $gates = [];

    /** @var array<string, true> */
    private array $taggedGateKeys = [];

    /** @var array<string, true> */
    private array $ignoredTaggedGateKeys = [];

    /** @var array<class-string<PluginActivationGate>, true> */
    private array $fallbackTaggedGateClasses = [];

    private bool $sealed = false;

    private bool $compiling = false;

    public function __construct(private readonly string $configPath = 'packman.plugins') {}

    /** @param class-string<ExtensionPlugin> $class */
    public function builtIn(string $class): void
    {
        if (isset($this->builtIn[$class])) {
            return;
        }

        $this->guard();
        $this->builtIn[$class] = true;
    }

    /** @param class-string<PluginActivationGate> $gate */
    public function addActivationGate(string $gate): void
    {
        if (isset($this->gates[$gate]) || isset($this->taggedGateKeys[$gate])) {
            return;
        }

        $this->guard();
        $this->gates[$gate] = true;
    }

    /** @param class-string<PluginActivationGate>|null $except */
    public function activationGate(Container $container, ?string $except = null): ?PluginActivationGate
    {
        /** @var list<PluginActivationGate> $gates */
        $gates = [];

        $append = static function (PluginActivationGate $gate) use (&$gates): void {
            if (! in_array($gate, $gates, true)) {
                $gates[] = $gate;
            }
        };

        if ($container->bound(PluginActivationGate::class)) {
            $append($this->resolveGate($container, PluginActivationGate::class));
        }

        foreach (array_keys($this->gates) as $class) {
            if ($class === $except) {
                continue;
            }

            $append($this->resolveGate($container, $class));
        }

        foreach ($this->resolveTaggedGates($container, $except) as $gate) {
            $append($gate);
        }

        return match (count($gates)) {
            0 => null,
            1 => $gates[0],
            default => new CombinedActivationGate($gates),
        };
    }

    public function assertNoLateTaggedRegistrations(Container $container): void
    {
        if (! $this->sealed) {
            return;
        }

        $pluginAbstracts = self::taggedAbstracts($container, ExtensionPlugin::class);

        if ($pluginAbstracts !== null) {
            foreach (array_values(array_unique($pluginAbstracts)) as $abstract) {
                if (isset($this->seenTaggedPluginKeys[$abstract])) {
                    continue;
                }

                $plugin = $container->make($abstract);

                if ($plugin instanceof ExtensionPlugin) {
                    $this->builtIn($plugin::class);
                }
            }
        } else {
            foreach ($container->tagged(ExtensionPlugin::class) as $plugin) {
                if ($plugin instanceof ExtensionPlugin) {
                    $this->builtIn($plugin::class);
                }
            }
        }

        $gateAbstracts = self::taggedAbstracts($container, PluginActivationGate::class);

        if ($gateAbstracts !== null) {
            foreach (array_values(array_unique($gateAbstracts)) as $abstract) {
                if (
                    isset($this->taggedGateKeys[$abstract])
                    || isset($this->gates[$abstract])
                    || isset($this->ignoredTaggedGateKeys[$abstract])
                ) {
                    continue;
                }

                $gate = $container->make($abstract);

                if ($gate instanceof PluginActivationGate) {
                    throw RegistryFrozenException::forRegistry('plugin');
                }
            }
        } else {
            foreach ($container->tagged(PluginActivationGate::class) as $gate) {
                if (
                    $gate instanceof PluginActivationGate
                    && ! isset($this->gates[$gate::class])
                    && ! isset($this->fallbackTaggedGateClasses[$gate::class])
                ) {
                    throw RegistryFrozenException::forRegistry('plugin');
                }
            }
        }
    }

    /** @param class-string<PluginActivationGate> $class */
    private function resolveGate(Container $container, string $class): PluginActivationGate
    {
        $gate = $container->make($class);

        if (! $gate instanceof PluginActivationGate) {
            throw new InvalidConfiguration(["packman.plugins: activation gate '{$class}' must implement ".PluginActivationGate::class]);
        }

        return $gate;
    }

    private function guard(): void
    {
        if ($this->sealed || $this->compiling) {
            throw RegistryFrozenException::forRegistry('plugin');
        }
    }

    public function hasBuiltIn(): bool
    {
        return $this->builtIn !== [];
    }

    /** @return list<class-string<ExtensionPlugin>> */
    public function builtInClasses(?Container $container = null): array
    {
        if ($container !== null) {
            $this->collectTaggedPlugins($container);
        }

        return array_keys($this->builtIn);
    }

    /**
     * @param  list<mixed>  $configured
     * @param  list<string>  $disabled
     */
    public function compile(Container $container, array $configured, array $disabled): FrozenContributions
    {
        if ($this->compiling) {
            throw new InvalidConfiguration(['packman.plugins: recursive plugin graph compilation']);
        }

        $this->compiling = true;

        try {
            $this->collectTaggedPlugins($container);

            $compiler = new PluginGraphCompiler(
                $container,
                database: self::configuredDriver($container),
                activationGate: $this->activationGate($container),
            );

            $registry = $compiler->compile($this->entries($configured), $disabled);
            $this->sealed = true;

            return $registry;
        } finally {
            $this->compiling = false;
        }
    }

    private function collectTaggedPlugins(Container $container): void
    {
        if ($this->sealed) {
            return;
        }

        $abstracts = self::taggedAbstracts($container, ExtensionPlugin::class);

        if ($abstracts !== null) {
            foreach (array_values(array_unique($abstracts)) as $abstract) {
                $plugin = $container->make($abstract);

                if ($plugin instanceof ExtensionPlugin) {
                    $this->builtIn[$plugin::class] = true;
                }

                $this->seenTaggedPluginKeys[$abstract] = true;
            }

            return;
        }

        foreach ($container->tagged(ExtensionPlugin::class) as $plugin) {
            if ($plugin instanceof ExtensionPlugin) {
                $this->builtIn[$plugin::class] = true;
            }
        }
    }

    /**
     * @param  class-string<PluginActivationGate>|null  $except
     * @return list<PluginActivationGate>
     */
    private function resolveTaggedGates(Container $container, ?string $except): array
    {
        $abstracts = self::taggedAbstracts($container, PluginActivationGate::class);

        if ($abstracts !== null) {
            if (! $this->sealed) {
                $discovered = [];
                $ignored = [];
                $resolved = [];

                foreach (array_values(array_unique($abstracts)) as $abstract) {
                    if (isset($this->gates[$abstract])) {
                        continue;
                    }

                    if ($except !== null && $abstract === $except) {
                        continue;
                    }

                    $candidate = $container->make($abstract);

                    if ($candidate instanceof PluginActivationGate) {
                        $discovered[$abstract] = true;
                        $resolved[] = $candidate;
                    } else {
                        $ignored[$abstract] = true;
                    }
                }

                if ($except === null) {
                    $this->taggedGateKeys = $discovered;
                    $this->ignoredTaggedGateKeys = $ignored;
                }

                return $resolved;
            }

            $resolved = [];

            foreach (array_keys($this->taggedGateKeys) as $abstract) {
                if (isset($this->gates[$abstract]) || ($except !== null && $abstract === $except)) {
                    continue;
                }

                $candidate = $container->make($abstract);

                if ($candidate instanceof PluginActivationGate) {
                    $resolved[] = $candidate;
                }
            }

            return $resolved;
        }

        $resolved = [];
        $classes = [];

        foreach ($container->tagged(PluginActivationGate::class) as $candidate) {
            if (! $candidate instanceof PluginActivationGate) {
                continue;
            }

            if ($except !== null && $candidate::class === $except) {
                continue;
            }

            if ($this->sealed && ! isset($this->fallbackTaggedGateClasses[$candidate::class])) {
                continue;
            }

            $classes[$candidate::class] = true;
            $resolved[] = $candidate;
        }

        if (! $this->sealed && $except === null) {
            $this->fallbackTaggedGateClasses = $classes;
        }

        return $resolved;
    }

    /** @return list<string>|null */
    private static function taggedAbstracts(Container $container, string $tag): ?array
    {
        if (! $container instanceof IlluminateContainer) {
            return null;
        }

        /** @var Closure(string): array<mixed> $readTags */
        $readTags = Closure::bind(
            fn (string $key): array => is_array($this->tags[$key] ?? null) ? $this->tags[$key] : [],
            $container,
            IlluminateContainer::class,
        );

        $tagEntries = $readTags($tag);

        $result = [];

        foreach ($tagEntries as $abstract) {
            if (is_string($abstract) && $abstract !== '') {
                $result[] = $abstract;
            }
        }

        return $result;
    }

    /**
     * @param  list<mixed>  $configuredPlugins
     * @return list<PluginEntry>
     */
    public function entries(array $configuredPlugins = []): array
    {
        $entries = [];

        foreach (array_keys($this->builtIn) as $class) {
            $entries[] = PluginEntry::builtIn($class);
        }

        foreach ($configuredPlugins as $index => $class) {
            if (! is_string($class) || $class === '') {
                throw new InvalidConfiguration(["{$this->configPath}.{$index}: expected a plugin class name"]);
            }

            /** @var class-string $class */
            $entries[] = PluginEntry::config($class, $index, $this->configPath);
        }

        return $entries;
    }

    private static function configuredDriver(Container $container): ?string
    {
        if (! $container->bound(Repository::class)) {
            return null;
        }

        $config = $container->make(Repository::class);
        $default = $config->get('database.default');

        if (! is_string($default) || $default === '') {
            return null;
        }

        $driver = $config->get('database.connections.'.$default.'.driver');

        return is_string($driver) && $driver !== '' ? $driver : null;
    }
}
