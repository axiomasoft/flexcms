<?php

declare(strict_types=1);

namespace Packman\Plugins\Internal\Wiring;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Internal\Contributions\FrozenContributions;
use Packman\Plugins\Internal\Graph\DiscoveredPlugin;
use Packman\Plugins\Internal\Graph\PluginCatalog;
use Packman\Plugins\Internal\Graph\PluginEntry;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Laravel\SchemaExtensions;
use ReflectionClass;
use Throwable;
use WeakMap;

/**
 * Container-bound per-application coordinator holding reentrancy guards and
 * facet-wiring state for {@see ExtensionRegistrar}.
 */
#[Internal]
final class PluginFacetCoordinator
{
    /** @var array<class-string, bool> */
    private static array $zeroArgInstantiable = [];

    private bool $resolvingGates = false;

    /** @var array<string, true> */
    private array $activeTargets = [];

    /** @var array<string, true> */
    private array $activePlugins = [];

    /** @var array<class-string, ?string> plugin class => early-wired optionsClass (or null) */
    private array $earlyConfigWired = [];

    /** @var array<class-string, true> */
    private array $earlyDiagnosticsWired = [];

    private bool $resolvingSchemaHooks = false;

    /** @var WeakMap<FrozenContributions, true> */
    private WeakMap $wiredContributions;

    public function __construct()
    {
        /** @var WeakMap<FrozenContributions, true> $wired */
        $wired = new WeakMap;
        $this->wiredContributions = $wired;
    }

    /** @return array{list<mixed>, list<string>} */
    public function pluginConfiguration(Application $app): array
    {
        if (! $app->bound(Repository::class)) {
            return [[], []];
        }

        $config = $app->make(Repository::class);
        $plugins = $config->get('packman.plugins', []);
        $disabled = $config->get('packman.disabled_plugins', []);

        return [
            is_array($plugins) ? array_values($plugins) : [],
            is_array($disabled) ? array_values(array_filter($disabled, static fn (mixed $id): bool => is_string($id) && $id !== '')) : [],
        ];
    }

    public function registerPluginOptions(Application $app, PluginCatalog $catalog, ?string $targetOptionsClass = null): void
    {
        if ($app->resolved(FrozenContributions::class)) {
            return;
        }

        // A gate can resolve its own options through this same container hook.
        if ($this->resolvingGates) {
            return;
        }

        $targetKey = $targetOptionsClass ?? '*';

        if (isset($this->activeTargets[$targetKey])) {
            return;
        }

        $this->activeTargets[$targetKey] = true;

        try {
            $this->registerEarlyFacets($app, $catalog, $targetOptionsClass);
        } finally {
            unset($this->activeTargets[$targetKey]);
        }
    }

    /** @param callable(Application): bool $hasPendingPlugins */
    public function registerSchemaResolutionHooks(Application $app, callable $hasPendingPlugins): void
    {
        $ensurePluginsWired = function (string $abstract, array $parameters, mixed $container) use ($hasPendingPlugins): void {
            if (! $container instanceof Application || $this->resolvingSchemaHooks || $container->resolved(FrozenContributions::class)) {
                return;
            }

            if (! $hasPendingPlugins($container)) {
                return;
            }

            $this->resolvingSchemaHooks = true;

            try {
                $contributions = $container->make(FrozenContributions::class);
                $this->wirePluginFacets($container, $contributions);
            } finally {
                $this->resolvingSchemaHooks = false;
            }
        };

        foreach ([SchemaMigrator::class, SchemaSets::class, SchemaOwnership::class] as $contract) {
            if (interface_exists($contract)) {
                $app->beforeResolving($contract, $ensurePluginsWired);
            }
        }
    }

    public function wirePluginFacets(Application $app, FrozenContributions $contributions): void
    {
        if (isset($this->wiredContributions[$contributions])) {
            return;
        }

        $this->wiredContributions[$contributions] = true;

        $schemaNouns = [];
        $hasSchemaExtensions = false;

        foreach ($contributions->describe() as $plugin) {
            $facet = $plugin->facets;

            if ($facet === null) {
                continue;
            }

            if ($facet->hasConfiguration && $facet->configRoot !== null && $facet->configRoot !== '') {
                ExtensionFacetRegistrar::registerConfiguration(
                    app: $app,
                    configRoot: $facet->configRoot,
                    defaultConfigPath: $facet->defaultConfigPath,
                    optionsClass: $facet->optionsClass,
                    configSectionClass: $facet->configSectionClass,
                );
            }

            if ($facet->hasSchema) {
                $hasSchemaExtensions = true;

                if ($facet->tableNouns !== []) {
                    $schemaNouns[$plugin->id] = [$facet->tablePrefix, $facet->tableNouns];
                }

                if ($facet->schemaSetProviders !== [] && class_exists(SchemaExtensions::class)) {
                    SchemaExtensions::registerProviders($app, ...$facet->schemaSetProviders);
                }
            }

            ExtensionFacetRegistrar::registerDiagnostics(
                app: $app,
                healthChecks: $facet->healthChecks,
                problemProviders: $facet->problemProviders,
                composerManifest: ExtensionFacetRegistrar::discoverComposerManifest($plugin->class),
            );
        }

        if ($hasSchemaExtensions && class_exists(SchemaExtensions::class)) {
            SchemaExtensions::registerExtensionModuleBoundary($app);
        }

        if ($schemaNouns !== [] && interface_exists(SchemaOwnership::class) && class_exists(SchemaExtensions::class)) {
            $declareAll = static function (SchemaOwnership $ownership) use ($schemaNouns): void {
                foreach ($schemaNouns as $owner => [$prefix, $nouns]) {
                    SchemaExtensions::ownershipFor($ownership, $prefix)->declare($owner, $nouns);
                }
            };

            if ($app->resolved(SchemaOwnership::class)) {
                $declareAll($app->make(SchemaOwnership::class));
            } else {
                $app->afterResolving(SchemaOwnership::class, static function (mixed $ownership) use ($declareAll): void {
                    if ($ownership instanceof SchemaOwnership) {
                        $declareAll($ownership);
                    }
                });
            }
        }
    }

    private function registerEarlyFacets(Application $app, PluginCatalog $catalog, ?string $targetOptionsClass): void
    {
        [$configured, $disabledIds] = $this->pluginConfiguration($app);
        $disabled = array_fill_keys($disabledIds, true);
        $classes = [...$catalog->builtInClasses($app), ...array_filter($configured, is_string(...))];
        $gate = null;
        $gateResolved = false;

        foreach (array_unique($classes) as $pluginClass) {
            if (! is_subclass_of($pluginClass, ExtensionPlugin::class)) {
                continue;
            }

            if ($targetOptionsClass !== null) {
                if (! is_subclass_of($pluginClass, WithConfiguration::class)) {
                    continue;
                }

                if (array_key_exists($pluginClass, $this->earlyConfigWired)) {
                    if ($this->earlyConfigWired[$pluginClass] === $targetOptionsClass) {
                        return;
                    }

                    continue;
                }
            } else {
                $needsConfig = is_subclass_of($pluginClass, WithConfiguration::class)
                    && ! array_key_exists($pluginClass, $this->earlyConfigWired);
                $needsDiagnostics = is_subclass_of($pluginClass, WithDiagnostics::class)
                    && ! isset($this->earlyDiagnosticsWired[$pluginClass]);

                if (! $needsConfig && ! $needsDiagnostics) {
                    continue;
                }
            }

            if (! self::isZeroArgInstantiable($pluginClass)) {
                continue;
            }

            try {
                $candidate = new DiscoveredPlugin(PluginEntry::builtIn($pluginClass), new $pluginClass);
                $id = $candidate->manifest->id;
            } catch (Throwable) {
                continue;
            }

            if (isset($disabled[$id])) {
                continue;
            }

            if (! $gateResolved) {
                $this->resolvingGates = true;

                try {
                    $gate = $catalog->activationGate($app);
                } finally {
                    $this->resolvingGates = false;
                }

                $gateResolved = true;
            }

            if ($gate !== null && ! $gate->isEnabled($id)) {
                continue;
            }

            if (isset($this->activePlugins[$pluginClass])) {
                continue;
            }

            $this->activePlugins[$pluginClass] = true;

            try {
                $plugin = $candidate->activeInstance($app);
            } finally {
                unset($this->activePlugins[$pluginClass]);
            }

            if ($plugin instanceof WithConfiguration) {
                $optionsClass = $plugin->optionsClass();

                if (! array_key_exists($pluginClass, $this->earlyConfigWired)) {
                    ExtensionFacetRegistrar::registerConfiguration(
                        app: $app,
                        configRoot: $plugin->configRoot(),
                        defaultConfigPath: $plugin->defaultConfigPath(),
                        optionsClass: $optionsClass,
                        configSectionClass: $plugin->configSectionClass(),
                    );
                    $this->earlyConfigWired[$pluginClass] = $optionsClass;
                }

                if ($targetOptionsClass !== null && $optionsClass === $targetOptionsClass) {
                    return;
                }
            }

            if ($targetOptionsClass === null && $plugin instanceof WithDiagnostics && ! isset($this->earlyDiagnosticsWired[$pluginClass])) {
                ExtensionFacetRegistrar::registerDiagnostics(
                    app: $app,
                    healthChecks: $plugin->healthChecks(),
                    problemProviders: $plugin->problemProviders(),
                    composerManifest: ExtensionFacetRegistrar::discoverComposerManifest($plugin::class),
                );
                $this->earlyDiagnosticsWired[$pluginClass] = true;
            }
        }
    }

    /** @param class-string $pluginClass */
    private static function isZeroArgInstantiable(string $pluginClass): bool
    {
        return self::$zeroArgInstantiable[$pluginClass] ??= (static function (string $class): bool {
            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();

            return ! $reflection->isAbstract()
                && ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0);
        })($pluginClass);
    }
}
