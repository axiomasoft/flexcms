<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Operations\Internal\Pipeline\UnsafePipelineOverrides;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\ChatomPluginActivationGate;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaComponentInputs;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Support\Arr;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\CompileContext;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The only runtime reader of the framework config repository (besides ServiceProvider::register()).
 * Collects the registered sections, the config roots they read and the CompileContext, then either
 * hydrates the fingerprint-matching cache or compiles.
 */
#[Internal]
final readonly class DefinitionsLoader
{
    public function __construct(
        private Application $app,
        private SectionCompiler $sections = new SectionCompiler,
    ) {}

    public function load(): RuntimeDefinitions
    {
        $cache = $this->cache();
        [$compiled, , $context, $components, $fingerprint, $graph] = $this->prepare(cache: $cache);

        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            return ConfigurationCompiler::build($compiled, $context, $components, $graph, $this->unsafeReplacements());
        }

        return $cache->read($fingerprint) ?? ConfigurationCompiler::build($compiled, $context, $components, $graph);
    }

    /**
     * Compile from the live config with dotted-path overrides, without changing the config or the cache.
     *
     * @param  array<string, mixed>  $overrides  e.g. ['chatom.ids.default' => 'ulid']
     */
    public function compileWith(array $overrides): RuntimeDefinitions
    {
        [$compiled, , $context, $components, , $graph] = $this->prepare($overrides);

        return ConfigurationCompiler::build($compiled, $context, $components, $graph, $this->unsafeReplacements());
    }

    /** Compile from the live config and write the cache (chatom:optimize). */
    public function optimize(): RuntimeDefinitions
    {
        if ($this->app->bound(UnsafePipelineOverrides::class)) {
            throw new LogicException('Cannot cache definitions with unsafe pipeline overrides.');
        }
        [$compiled, , $context, $components, $fingerprint, $graph] = $this->prepare();
        $definitions = ConfigurationCompiler::build($compiled, $context, $components, $graph);
        $this->cache()->write($definitions, $fingerprint);

        return $definitions;
    }

    /**
     * Core stage handlers replaced by chatom's own tests; never part of CompileContext or the cache fingerprint.
     *
     * @return array<string, class-string<Stage>>
     */
    private function unsafeReplacements(): array
    {
        return $this->app->bound(UnsafePipelineOverrides::class) ? $this->app->make(UnsafePipelineOverrides::class)->replacements() : [];
    }

    public function cache(): DefinitionsCache
    {
        return new DefinitionsCache($this->app->bootstrapPath('cache/chatom.php'));
    }

    /**
     * The one preparation path of load() and optimize(): the plugin graph (from the cache when its key matches, so no
     * plugin is instantiated), stage 1 and schema component materialization run before the cache lookup; a cached
     * stage 2 is never repeated.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{CompiledSections, array<string, mixed>, CompileContext, list<SchemaComponent>, string, CompiledPluginGraph}
     */
    private function prepare(array $overrides = [], ?DefinitionsCache $cache = null): array
    {
        $graph = $this->graph($overrides, $cache);
        [$sections, $roots, $context] = $this->inputs($graph);
        foreach ($overrides as $path => $value) {
            Arr::set($roots, $path, $value);
        }
        $roots = Values::record($roots);
        $compiled = ConfigurationCompiler::withPluginContributions($this->sections->compile($sections, $roots, $context), $graph);
        $actorKinds = [];

        if ($graph->agents !== []) {
            foreach ($compiled->get(ActorSettings::class)->providers as $class) {
                $parameters = [];
                foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();

                    if ($type instanceof ReflectionNamedType && isset($compiled->settings[$type->getName()])) {
                        $parameters[$parameter->getName()] = $compiled->settings[$type->getName()];
                    }
                }
                $provider = Values::makeAs($this->app, $class, ActorProvider::class, $parameters);
                $actorKinds[$provider->type()] = $provider->kind();
            }
            $problems = [];
            foreach ($graph->agents as $type => $definition) {
                if (($actorKinds[$type] ?? null) !== ActorKind::Agent) {
                    $problems[] = "AGENT_ACTOR_PROVIDER {$type} requires a registered ActorKind::Agent provider";
                }
                foreach ($definition->allowedAgentOrigins as $origin) {
                    if (($actorKinds[$origin] ?? null) !== ActorKind::Agent) {
                        $problems[] = "AGENT_ACTOR_PROVIDER {$origin} in origin allowlist requires an agent provider";
                    }
                }
            }

            if ($problems !== []) {
                throw InvalidPluginGraphException::fromProblems($problems);
            }
        }
        $codec = new DefinitionsCodec;
        $components = [];
        foreach ($graph->schemaComponents as $class) {
            // The component factory only receives the compiled sections; its result is codec-safe pure data.
            $component = Values::makeAs($this->app, $class, SchemaComponent::class, ['sections' => $compiled]);
            $graph->assertMaterializedIdentity('schema', $class, $component->id());

            $copy = $codec->decode($codec->encode($component, 'schema-components.'.$class));

            if (! $copy instanceof SchemaComponent || $codec->encode($copy, 'schema-components.'.$class) !== $codec->encode($component, 'schema-components.'.$class)) {
                throw new LogicException('Schema component does not round-trip: '.$class);
            }
            $components[] = $copy;
        }
        PluginGraphCompiler::assertNodeSchemas($graph, $components);
        $fingerprint = DefinitionsCache::fingerprint(
            $roots,
            array_map(static fn (ConfigSection $s): string => $s::class, $sections),
            $context,
            SchemaComponentInputs::fingerprintPayload($components, $codec),
            $codec->encode($graph),
        );

        return [$compiled, $roots, $context, $components, $fingerprint, $graph];
    }

    /**
     * The compiled plugin graph. Its key covers every compiler input without instantiating a plugin
     * (DefinitionsCache::graphKey()).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function graph(array $overrides, ?DefinitionsCache $cache): CompiledPluginGraph
    {
        $config = $this->app->make('config');
        $plugins = Plugins::registered($this->app);

        $packmanConfigured = $config->get('packman.plugins', []);
        if (is_array($packmanConfigured)) {
            foreach ($packmanConfigured as $candidate) {
                if (is_string($candidate) && is_a($candidate, ExtensionPlugin::class, true) && ! in_array($candidate, $plugins, true)) {
                    $plugins[] = $candidate;
                }
            }
        }

        $chatomDisabled = array_key_exists('chatom.plugins.disabled', $overrides)
            ? $overrides['chatom.plugins.disabled']
            : $config->get('chatom.plugins.disabled', []);
        $packmanDisabled = array_key_exists('packman.disabled_plugins', $overrides)
            ? $overrides['packman.disabled_plugins']
            : $config->get('packman.disabled_plugins', []);

        // A malformed value is reported by PluginsSection; the graph compiles without it.
        $disabled = is_array($chatomDisabled) ? array_values(array_filter($chatomDisabled, is_string(...))) : [];
        $globalDisabled = is_array($packmanDisabled) ? array_values(array_filter($packmanDisabled, is_string(...))) : [];

        // The host list spans every product. Only this graph's members participate in its dependency checks.
        $gate = ExtensionRegistrar::activationGateFor($this->app, except: ChatomPluginActivationGate::class);
        if (in_array('chatom.core', $globalDisabled, true) || in_array('chatom.core', $disabled, true) || $gate?->isEnabled('chatom.core') === false) {
            throw InvalidPluginGraphException::fromProblems(['PLUGIN_DISABLED_DEPENDENCY Chatom requires chatom.core']);
        }
        if ($gate instanceof PluginActivationGate || $globalDisabled !== []) {
            foreach ($plugins as $pluginClass) {
                $reflection = new ReflectionClass($pluginClass);

                if ($reflection->isInstantiable() && ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0) {
                    $pluginId = (new $pluginClass)->manifest()->id;
                    if (in_array($pluginId, $globalDisabled, true) || $gate?->isEnabled($pluginId) === false) {
                        $disabled[] = $pluginId;
                    }
                }
            }
        }

        $disabled = array_values(array_unique($disabled));
        $key = DefinitionsCache::graphKey($plugins, $disabled);
        $graph = $cache?->graph($key) ?? (new PluginGraphCompiler)->compile($plugins, $disabled, $key);
        SectionRegistrar::bindSettings($this->app, ...$graph->sections);

        return $graph;
    }

    /** @return array{list<ConfigSection>, array<string, mixed>, CompileContext} */
    private function inputs(CompiledPluginGraph $graph): array
    {
        /** @var list<ConfigSection> $sections */
        $sections = [
            ...iterator_to_array($this->app->tagged(SectionRegistrar::TAG), false),
            ...array_map(static fn (string $class): ConfigSection => new $class, $graph->sections),
        ];
        $config = $this->app->make('config');
        foreach ($sections as $section) {
            $graph->assertMaterializedIdentity('config', $section::class, $section->key());
        }
        $roots = [];
        foreach ($sections as $section) {
            $root = explode('.', $section->key())[0];
            $roots[$root] ??= $config->get($root, []);
        }
        $connections = $config->get('database.connections', []);
        $identities = $prefixes = [];
        foreach (is_array($connections) ? $connections : [] as $name => $connection) {
            $connection = (new ConfigurationUrlParser)->parseConfiguration(is_array($connection) ? Values::record($connection) : Values::string($connection));
            $identities[(string) $name] = ConnectionIdentity::of((string) $name, $connection);
            $prefixes[(string) $name] = Values::string($connection['prefix'] ?? '');
        }
        $context = new CompileContext(
            environment: $this->app->environment(),
            defaultConnection: Values::string($config->get('database.default', '')),
            connections: is_array($connections) ? array_map(strval(...), array_keys($connections)) : [],
            userModelFallback: is_string($model = $config->get('auth.providers.users.model')) ? $model : null,
            allowUnsafe: filter_var($config->get('chatom.unsafe.allow_in_production', false), FILTER_VALIDATE_BOOL),
            connectionIdentities: $identities,
            connectionPrefixes: $prefixes,
            appName: Values::string($config->get('app.name', 'Laravel')),
            extras: ['stages' => $graph->stages],
        );

        return [$sections, $roots, $context];
    }
}
