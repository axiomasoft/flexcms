<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Documents\Internal\LinkCardCodec;
use Chatom\Documents\NodeDefinition;
use Chatom\Http\RouteContribution;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Data\CommandDefinition;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\Data\PrunerDefinition;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\Exceptions\InvalidPluginException;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\Compilation\CapabilitiesDriversCompiler;
use Chatom\Plugins\Internal\Compilation\ChannelsCompiler;
use Chatom\Plugins\Internal\Compilation\ConfigSchemaCompiler;
use Chatom\Plugins\Internal\Compilation\ContentCompiler;
use Chatom\Plugins\Internal\Compilation\ContributionChecks;
use Chatom\Plugins\Internal\Compilation\DeliveryCompiler;
use Chatom\Plugins\Internal\Compilation\DiagnosticsCompiler;
use Chatom\Plugins\Internal\Compilation\HttpCompiler;
use Chatom\Plugins\Internal\Compilation\IdentityCompiler;
use Chatom\Plugins\Internal\Compilation\OperationsStagesCompiler;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RebuilderDefinition;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Storage\Contracts\MessageFileSource;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
use Packman\Extensions\ExtensionInspector;
use Packman\Plugins\Concerns\RegistersNothing;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Testing\PluginGraph as PackmanPluginGraph;
use ReflectionClass;
use ReflectionMethod;
use ValueError;

/**
 * Compiles the registered plugins into one CompiledPluginGraph:
 *
 *   1. instantiate each class with `new $class()` and collect manifest + registrar declarations;
 *   2. validate ids, disabled ids, dependencies, namespaces and contribution keys — every problem
 *      of every plugin is reported in one InvalidPluginGraphException, sorted;
 *   3. order the enabled plugins topologically by `requires`, breaking ties alphabetically by id;
 *   4. merge their contributions in that order.
 *
 * No ambient container or config access; checks schema files under the resource root of each manifest.
 * The registration order never matters.
 *
 * @phpstan-import-type Declarations from PluginRegistrar
 * @phpstan-import-type NormalizedDeclarations from PluginRegistrar
 */
#[Internal]
final class PluginGraphCompiler
{
    /** Core contributions compiled into every graph; not a plugin. @var list<class-string<SchemaComponent>> */
    public const array CORE_SCHEMA_COMPONENTS = [CoreSchemaComponent::class, AuditSchemaComponent::class, RegistrySchemaComponent::class];

    /** @var list<string> */
    private array $problems = [];

    /**
     * Built-in document nodes compiled into every graph; not a plugin.
     *
     * @return list<NodeDefinition>
     */
    public static function coreNodes(): array
    {
        return [NodeDefinition::make('chatom.link-card')->codec(LinkCardCodec::class)];
    }

    /**
     * @param  list<class-string>  $plugins  Plugins::registered()
     * @param  list<string>  $disabled  chatom.plugins.disabled
     *
     * @throws InvalidPluginException a plugin class or manifest is malformed
     * @throws InvalidPluginGraphException
     */
    public function compile(array $plugins, array $disabled = [], string $key = ''): CompiledPluginGraph
    {
        $this->problems = [];
        [$rawNodes, $requiresByPlugin, $instances] = $this->nodes($plugins);
        $disabled = array_values(array_unique($disabled));
        sort($disabled, SORT_STRING);

        foreach ($disabled as $id) {
            if (! isset($rawNodes[$id])) {
                $this->problems[] = "PLUGIN_UNKNOWN_DISABLED {$id}";
            }
        }

        $enabled = array_diff_key($rawNodes, array_flip($disabled));
        $order = $this->topologicalOrder($enabled, $rawNodes, $requiresByPlugin, $disabled);

        $orderedEnabled = [];
        foreach ($order as $id) {
            $orderedEnabled[$id] = $enabled[$id];
        }
        $enabled = $orderedEnabled;

        if ($this->problems === []) {
            $this->mergePackmanRegisterContributions($enabled, $instances);
        }

        $nodes = $rawNodes;
        foreach ($enabled as $id => $node) {
            $nodes[$id] = $node;
        }

        $resourceRoots = $databases = [];
        foreach ($enabled as $id => $node) {
            $resourceRoots[$id] = $node['manifest']->resourceRoot;
            $databases[$id] = $node['manifest']->databases;
        }

        $registrations = [];
        $checks = new ContributionChecks($this->problems);
        foreach ($enabled as $owner => $node) {
            $checks->registerOwner($owner, $node['class']);
        }
        $identities = new IdentityCompiler($checks)->compile($enabled, $registrations);
        $contributions = [
            ...new ConfigSchemaCompiler($checks)->compile($enabled),
            ...new OperationsStagesCompiler($checks)->compile($enabled),
            ...new ChannelsCompiler($checks)->compile($enabled),
            ...new CapabilitiesDriversCompiler($checks)->compile($enabled),
            ...new HttpCompiler($checks)->compile($enabled, $nodes),
            ...new DiagnosticsCompiler($checks)->compile($enabled),
            ...new DeliveryCompiler($checks)->compile($enabled),
            ...new ContentCompiler($checks)->compile($enabled),
        ];

        if ($this->problems !== []) {
            throw InvalidPluginGraphException::fromProblems($this->problems);
        }

        return new CompiledPluginGraph(
            ...$contributions,
            key: $key,
            order: $order,
            resourceRoots: $resourceRoots,
            databases: $databases,
            disabled: $disabled,
            pluginClasses: array_map(static fn (array $node): string => $node['class'], $enabled),
            identities: $identities,
            registrations: $registrations,
            installedHttp: array_map(static fn (array $node): array => ['class' => $node['class'], 'manifest' => $node['manifest'], 'declarations' => ['routeGroups' => $node['declarations']['routeGroups'] ?? []]], $nodes),
        );
    }

    /**
     * PLUGIN_DATABASE: every space connection driver must be supported by each enabled plugin that limits databases.
     *
     * @param  array<string, string>  $spaceDrivers  space id => database driver
     *
     * @throws InvalidPluginGraphException
     */
    public static function assertDatabases(CompiledPluginGraph $graph, array $spaceDrivers): void
    {
        $problems = [];
        foreach ($graph->databases as $id => $databases) {
            if ($databases === []) {
                continue;
            }
            foreach ($spaceDrivers as $space => $driver) {
                if (! in_array($driver, $databases, true)) {
                    $problems[] = "PLUGIN_DATABASE {$id} does not support [{$driver}] of space [{$space}] (supports ".implode(', ', $databases).')';
                }
            }
        }

        if ($problems !== []) {
            throw InvalidPluginGraphException::fromProblems($problems);
        }
    }

    /**
     * NODE_CHILD_STATE: the `schemaComponent` id of a child-state node must be the id of a schema component of the
     * same plugin. Needs the built components (an id comes from an instance), so the definitions loader runs it after
     * building them.
     *
     * @param  list<SchemaComponent>  $components  built from `$graph->schemaComponents`, same order
     *
     * @throws InvalidPluginGraphException
     */
    public static function assertNodeSchemas(CompiledPluginGraph $graph, array $components): void
    {
        $ids = [];
        foreach ($graph->schemaComponents as $index => $class) {
            if (isset($components[$index], $graph->schemaOwners[$class])) {
                $ids[$graph->schemaOwners[$class]][] = $components[$index]->id();
            }
        }
        $problems = [];
        foreach ($graph->nodes as $slug => $definition) {
            $owner = $graph->nodeOwners[$slug] ?? 'core';

            if ($definition->schemaComponent === null || in_array($definition->schemaComponent, $ids[$owner] ?? [], true)) {
                continue;
            }
            $problems[] = "NODE_CHILD_STATE {$owner} node {$slug} schemaComponent [{$definition->schemaComponent}] is not a schema component of the plugin (it has: ".implode(', ', $ids[$owner] ?? ['none']).')';
        }

        if ($problems !== []) {
            throw InvalidPluginGraphException::fromProblems($problems);
        }
    }

    /** Segment an operation id of the plugin starts with: 'chatom.forum' → 'forum', 'acme.badge' → 'badge'. */
    public static function operationSegment(string $pluginId): string
    {
        $parts = explode('.', $pluginId);

        return end($parts);
    }

    /**
     * @param  array<string, array{class: class-string, manifest: PluginManifest, declarations: Declarations}>  $enabled
     * @param  array<string, array{class: class-string, manifest: PluginManifest, declarations: Declarations}>  $allNodes
     * @param  array<string, list<string>>  $requiresByPlugin
     * @param  list<string>  $disabled
     * @return list<string>
     */
    private function topologicalOrder(array $enabled, array $allNodes, array $requiresByPlugin, array $disabled): array
    {
        $dependencies = [];

        foreach ($enabled as $id => $_node) {
            $after = [];

            foreach ($requiresByPlugin[$id] ?? [] as $required) {
                if ($required === $id) {
                    $this->problems[] = "PLUGIN_DEPENDENCY_CYCLE {$id}";

                    continue;
                }

                if (in_array($required, $disabled, true)) {
                    $this->problems[] = "PLUGIN_DISABLED_DEPENDENCY {$id} requires disabled {$required}";

                    continue;
                }

                if ($required === 'chatom.core' && ! isset($allNodes[$required])) {
                    continue;
                }

                if (! isset($allNodes[$required])) {
                    $this->problems[] = "PLUGIN_MISSING_DEPENDENCY {$id} requires {$required}";

                    continue;
                }

                if (isset($enabled[$required])) {
                    $after[] = $required;
                }
            }

            $dependencies[$id] = array_values(array_unique($after));
        }

        $remaining = $dependencies;
        $order = [];

        while ($remaining !== []) {
            $ready = array_keys(array_filter(
                $remaining,
                static fn (array $after): bool => array_diff($after, $order) === [],
            ));

            if ($ready === []) {
                $cycle = array_keys($remaining);
                sort($cycle, SORT_STRING);
                $this->problems[] = 'PLUGIN_DEPENDENCY_CYCLE '.implode(', ', $cycle);
                array_push($order, ...$cycle);

                break;
            }

            sort($ready, SORT_STRING);
            $next = $ready[0];
            $order[] = $next;
            unset($remaining[$next]);
        }

        return $order;
    }

    /**
     * @param  list<class-string>  $plugins
     * @return array{
     *     0: array<string, array{class: class-string, manifest: PluginManifest, declarations: Declarations}>,
     *     1: array<string, list<string>>,
     *     2: array<string, ExtensionPlugin>
     * }
     */
    private function nodes(array $plugins): array
    {
        $nodes = [];
        $requiresByPlugin = [];
        $instances = [];
        $classes = [];
        sort($plugins, SORT_STRING);

        foreach ($plugins as $class) {
            $plugin = $this->instantiate($class);
            [$manifest, $declarations, $requires] = $this->compileExtensionPlugin($plugin);

            if (isset($declarations['routeGroups'])) {
                usort($declarations['routeGroups'], static fn (RouteContribution $a, RouteContribution $b): int => $a->id <=> $b->id);
            }
            $classes[$manifest->id][] = $class;

            if (count($classes[$manifest->id]) > 1) {
                $this->problems[] = "PLUGIN_DUPLICATE_ID {$manifest->id} (".implode(', ', $classes[$manifest->id]).')';

                continue;
            }

            if ($this->reserved($manifest->id) && ! $this->ownsReservedId($manifest->id, $class)) {
                $this->problems[] = "PLUGIN_RESERVED_ID {$manifest->id} ({$class})";
            }

            $nodes[$manifest->id] = ['class' => $class, 'manifest' => $manifest, 'declarations' => $declarations];
            $requiresByPlugin[$manifest->id] = $requires;
            $instances[$manifest->id] = $plugin;
        }

        ksort($nodes, SORT_STRING);

        return [$nodes, $requiresByPlugin, $instances];
    }

    /**
     * @param  array<string, array{class: class-string, manifest: PluginManifest, declarations: Declarations}>  $enabled
     * @param  array<string, ExtensionPlugin>  $instances
     */
    private function mergePackmanRegisterContributions(array &$enabled, array $instances): void
    {
        $targets = [];
        foreach ($enabled as $id => $node) {
            $plugin = $instances[$id] ?? null;

            if ($plugin === null || $node['class'] === ChatomCorePlugin::class) {
                continue;
            }

            if ($this->declaresImperativeRegister($plugin)) {
                $targets[$id] = $node['class'];
            }
        }

        if ($targets === []) {
            return;
        }

        $builtIn = [ChatomCorePlugin::class];
        foreach ($enabled as $depId => $depNode) {
            if (! isset($targets[$depId]) && $depNode['class'] !== ChatomCorePlugin::class) {
                /** @var class-string<ExtensionPlugin> $depClass */
                $depClass = $depNode['class'];
                $builtIn[] = $depClass;
            }
        }

        try {
            $packmanGraph = PackmanPluginGraph::compile(
                container: new Container,
                plugins: array_values($targets),
                corePluginId: 'chatom.core',
                builtIn: $builtIn,
            );
        } catch (InvalidConfiguration $exception) {
            foreach ($exception->violations as $violation) {
                $this->problems[] = 'PLUGIN_INVALID_CONTRIBUTION '.$violation;
            }

            return;
        }

        foreach ($targets as $targetId => $_class) {
            $registrar = new PluginRegistrar($targetId);
            $existing = $enabled[$targetId]['declarations'];

            foreach ($packmanGraph->slotContributions() as $slot => $slotList) {
                foreach ($slotList as $sc) {
                    if ($sc->pluginId !== $targetId) {
                        continue;
                    }

                    if ($slot === DriverFactory::class && is_a($sc->implementation, DriverFactory::class, true)) {
                        [$kind, $name] = array_pad(explode('.', $sc->id, 2), 2, '');

                        if (! $this->hasDriver($existing['drivers'] ?? [], $kind, $name)) {
                            try {
                                $registrar->driver(DriverKind::from($kind), $name, $sc->implementation);
                            } catch (ValueError) {
                                $this->problems[] = "PLUGIN_INVALID_CONTRIBUTION {$targetId} driver kind [{$kind}] is invalid";
                            }
                        }
                    } elseif ($slot === OutboxConsumer::class && is_a($sc->implementation, OutboxConsumer::class, true)) {
                        $consumerKey = $sc->key ?? $sc->id;

                        if (! $this->hasHandler($existing['outboxConsumers'] ?? [], $sc->implementation)) {
                            $registrar->outboxConsumer(new OutboxConsumerDefinition($consumerKey, $sc->implementation));
                        }
                    } elseif (($slot === PackmanHealthCheck::class || $slot === HealthCheck::class) && (is_a($sc->implementation, PackmanHealthCheck::class, true) || is_a($sc->implementation, HealthCheck::class, true))) {
                        $checkCode = $sc->key ?? $sc->id;

                        if (! $this->hasHandler($existing['healthChecks'] ?? [], $sc->implementation)) {
                            /** @var class-string<HealthCheck> $handler */
                            $handler = $sc->implementation;
                            $registrar->healthCheck(new HealthCheckDefinition($checkCode, $handler));
                        }
                    }
                }
            }

            if (method_exists($packmanGraph, 'providers')) {
                /** @var array<class-string, list<object>> $providers */
                $providers = $packmanGraph->providers();
                foreach ($providers[MessageFileSource::class] ?? [] as $provider) {
                    $providerPlugin = get_object_vars($provider)['pluginId'] ?? null;
                    $impl = get_object_vars($provider)['implementation'] ?? null;

                    if ($providerPlugin === $targetId && is_string($impl) && is_a($impl, MessageFileSource::class, true) && ! in_array($impl, $existing['messageFiles'] ?? [], true)) {
                        $registrar->messageFiles($impl);
                    }
                }
            }

            foreach ($packmanGraph->describe() as $description) {
                if ($description->id !== $targetId) {
                    continue;
                }

                foreach ($description->contributions as $item) {
                    $itemClass = $item->class;

                    if (is_a($itemClass, OutboxConsumer::class, true) && ! $this->hasHandler($existing['outboxConsumers'] ?? [], $itemClass)) {
                        $registrar->outboxConsumer(new OutboxConsumerDefinition($item->key, $itemClass));
                    } elseif ((is_a($itemClass, HealthCheck::class, true) || is_a($itemClass, PackmanHealthCheck::class, true) || is_a($itemClass, DoctorCheck::class, true)) && ! $this->hasHandler($existing['healthChecks'] ?? [], $itemClass)) {
                        /** @var class-string<HealthCheck> $healthClass */
                        $healthClass = $itemClass;
                        $registrar->healthCheck(new HealthCheckDefinition($item->key, $healthClass));
                    } elseif (is_a($itemClass, Command::class, true) && ! $this->hasHandler($existing['commands'] ?? [], $itemClass)) {
                        $registrar->commands(new CommandDefinition($item->key, $itemClass));
                    } elseif (is_a($itemClass, SchemaComponent::class, true) && ! $this->hasHandler($existing['schema'] ?? [], $itemClass)) {
                        $registrar->schema(new SchemaDefinition($item->key, $itemClass));
                    } elseif (is_a($itemClass, ConfigSection::class, true) && ! $this->hasHandler($existing['config'] ?? [], $itemClass)) {
                        $registrar->config(new ConfigSectionDefinition($item->key, $itemClass));
                    } elseif (is_a($itemClass, ProjectionRebuilder::class, true) && ! $this->hasHandler($existing['rebuilders'] ?? [], $itemClass)) {
                        $registrar->rebuilder(new RebuilderDefinition($item->key, $itemClass));
                    } elseif (is_a($itemClass, RetentionPruner::class, true) && ! $this->hasHandler($existing['pruners'] ?? [], $itemClass)) {
                        $registrar->pruner(new PrunerDefinition($item->key, $itemClass));
                    }
                }
            }

            foreach ($registrar->declarations() as $slotKey => $items) {
                $enabled[$targetId]['declarations'][$slotKey] = [
                    ...($enabled[$targetId]['declarations'][$slotKey] ?? []),
                    ...$items,
                ];
            }
        }
    }

    /** @param list<mixed> $drivers */
    private function hasDriver(array $drivers, string $kind, string $name): bool
    {
        return array_any($drivers, fn ($driver): bool => is_array($driver) && ($driver[0] ?? null) === $kind && ($driver[1] ?? null) === $name);
    }

    /** @param list<mixed> $entries */
    private function hasHandler(array $entries, string $handler): bool
    {
        return array_any($entries, fn ($entry): bool => $entry === $handler || (is_object($entry) && ($entry->handler ?? null) === $handler));
    }

    private function declaresImperativeRegister(ExtensionPlugin $plugin): bool
    {
        if (in_array(RegistersNothing::class, class_uses_recursive($plugin), true)) {
            return false;
        }

        $method = new ReflectionMethod($plugin, 'register');
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();

        if (! is_string($file) || $start === false || $end === false || ! is_file($file)) {
            return true;
        }

        $lines = file($file);

        if (! is_array($lines)) {
            return true;
        }

        $slice = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        $open = strpos($slice, '{');
        $close = strrpos($slice, '}');

        if ($open === false || $close === false || $close <= $open) {
            return true;
        }

        $body = substr($slice, $open + 1, $close - $open - 1);
        $stripped = preg_replace('~/\*.*?\*/|//[^\r\n]*~s', '', $body);

        return trim($stripped ?? $body) !== '';
    }

    private function reserved(string $id): bool
    {
        return str_starts_with($id, 'chatom.') || str_starts_with($id, 'core');
    }

    /** The namespace policy alone does not establish a first-party owner. */
    /** @param class-string $class */
    private function ownsReservedId(string $id, string $class): bool
    {
        if (! str_starts_with($class, 'Chatom\\') || ! in_array($id, FirstPartyOwners::ids(), true)) {
            return false;
        }
        $directory = dirname((string) new ReflectionClass($class)->getFileName());
        while ($directory !== dirname($directory)) {
            if (is_file($file = $directory.'/composer.json')) {
                /** @var array{extra?: array{chatom?: array{owns?: array{'plugin-ids'?: list<string>}}}} $manifest */
                $manifest = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

                return in_array($id, $manifest['extra']['chatom']['owns']['plugin-ids'] ?? [], true);
            }
            $directory = dirname($directory);
        }

        return false;
    }

    /** @param class-string $class */
    private function instantiate(string $class): ExtensionPlugin
    {
        if (! is_a($class, ExtensionPlugin::class, true)) {
            throw InvalidPluginException::notAPlugin($class);
        }
        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw InvalidPluginException::constructor($class);
        }

        return new $class;
    }

    /**
     * @return array{0: PluginManifest, 1: Declarations, 2: list<string>}
     */
    private function compileExtensionPlugin(ExtensionPlugin $plugin): array
    {
        $pm = $plugin->manifest();
        $manifest = new PluginManifest($pm->id, $pm->resourceRoot, $pm->databases);
        $registrar = new PluginRegistrar($manifest->id);

        if ($plugin instanceof ChatomExtension) {
            $plugin->contribute($registrar);

            return [$manifest, $registrar->declarations(), $pm->requires];
        }

        $profile = ExtensionInspector::inspect($plugin);

        foreach ($profile->slotContributions as $entry) {
            if ($entry['slot'] === DriverFactory::class && is_a($entry['implementation'], DriverFactory::class, true)) {
                [$kind, $name] = array_pad(explode('.', $entry['id'], 2), 2, '');
                $registrar->driver(DriverKind::from($kind), $name, $entry['implementation']);
            } elseif ($entry['slot'] === OutboxConsumer::class && is_a($entry['implementation'], OutboxConsumer::class, true)) {
                $registrar->outboxConsumer(new OutboxConsumerDefinition(
                    $entry['key'] ?? $entry['id'],
                    $entry['implementation'],
                ));
            }
        }

        foreach ($profile->providedCapabilities as $contract => $provider) {
            if ($contract === MessageFileSource::class && is_string($provider) && is_a($provider, MessageFileSource::class, true)) {
                $registrar->messageFiles($provider);
            }
        }

        if ($profile->hasConfiguration && $profile->configSectionClass !== null && is_a($profile->configSectionClass, ConfigSection::class, true)) {
            $section = new ($profile->configSectionClass)();
            $registrar->config(new ConfigSectionDefinition($section->key(), $profile->configSectionClass));
        }

        return [$manifest, $registrar->declarations(), $pm->requires];
    }
}
