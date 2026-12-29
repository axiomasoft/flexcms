<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Operations\Internal\Pipeline\CompiledPipelines;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use LogicException;
use Packman\Attributes\Internal;

/**
 * The immutable result of compiling all configuration: one typed settings object per registered section,
 * plus the registries derived from them and the compiled plugin graph. Built once per application (or hydrated from bootstrap/cache),
 * never mutated, safe to share across requests and jobs.
 */
#[Internal]
final readonly class RuntimeDefinitions
{
    /**
     * @param  array<class-string, object>  $settings
     * @param  list<array<string, mixed>>  $schema  generated reference data (config-schema.json)
     * @param  list<string>  $unsafePaths  unsafe settings that are switched on
     */
    public function __construct(
        public array $settings,
        public SpaceRegistry $spaces,
        public CapabilityRegistry $capabilities,
        public string $digest,
        public array $schema,
        public array $unsafePaths,
        public CompiledPipelines $pipelines = new CompiledPipelines([]),
        public CompiledSchema $compiledSchema = new CompiledSchema([], [], []),
        public CompiledPluginGraph $plugins = new CompiledPluginGraph,
    ) {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function get(string $class): object
    {
        $settings = $this->settings[$class] ?? throw new LogicException("No config section produces {$class}; is its package's section registered?");

        /** @var T $settings */
        return $settings;
    }
}
