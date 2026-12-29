<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal\Compilation;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\PluginManifest;
use Chatom\Telemetry\Enums\ProjectionCode;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use ReflectionClass;

/** Also runs on DefinitionsCodec decode; cached data cannot skip the graph's structural checks. */
#[Internal]
final class GraphValidator
{
    public static function assertValid(CompiledPluginGraph $graph): void
    {
        self::assertCompiledContributions($graph);
        foreach (['sections', 'schemaComponents', 'commands', 'spaces', 'rebuilders', 'healthChecks', 'pruners', 'purgeMembers', 'outboxConsumers', 'messageContributors'] as $slot) {
            if (count(array_unique($graph->{$slot}, SORT_REGULAR)) !== count($graph->{$slot})) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: duplicate handler '.$slot);
            }
        }
        self::assertIdentities($graph->identities, $graph);
        $suffixes = [];
        foreach ($graph->spaceEntities as $entity => [$suffix]) {
            if (! isset($graph->models[$entity]) || isset($suffixes[$suffix])) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: model binding or suffix');
            }
            $suffixes[$suffix] = true;
        }
        self::assertPipelines($graph);
    }

    private static function assertIdentities(mixed $identities, CompiledPluginGraph $graph): void
    {
        if (! is_array($identities)) {
            throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: identity catalogue');
        }
        foreach ($identities as $slot => $claims) {
            if (! isset(ContributionCatalogue::DEFINITIONS[$slot]) || ! is_array($claims)) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: unknown identity slot');
            }
            $handlers = [];
            foreach ($claims as $key => $claim) {
                if (! is_string($key) || $key === '' || ! is_array($claim)
                    || ! is_string($claim['owner'] ?? null) || ! in_array($claim['owner'], $graph->order, true)
                    || ! is_string($claim['handler'] ?? null) || ! class_exists($claim['handler'])
                    || ! ContributionCatalogue::matchesType($slot, $claim['handler'])
                    || ! new ReflectionClass($claim['handler'])->isInstantiable()
                    || ! in_array($claim['handler'], $graph->{match ($slot) {
                        'config' => 'sections', 'schema' => 'schemaComponents', default => $slot,
                    }}, true)
                    || isset($handlers[$claim['handler']]) || ! is_array($claim['fields'] ?? null) || ! array_is_list($claim['fields'])) {
                    throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: inconsistent identity '.$slot);
                }
                $handlers[$claim['handler']] = true;
                $reserved = match ($slot) {
                    'healthChecks' => ContributionCatalogue::CORE_HEALTH,
                    'rebuilders' => array_column(ProjectionCode::cases(), 'value'),
                    'schema' => ['core', 'audit', 'registry'],
                    'outboxConsumers' => ['core.integration'],
                    'commands' => ContributionCatalogue::coreCommands(),
                    'messageContributors' => PluginContributions::RESERVED_MESSAGE_FIELDS,
                    default => [],
                };

                if (in_array($key, $reserved, true)) {
                    throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: reserved identity '.$slot);
                }
            }
        }
        $fields = [];
        foreach ($graph->identities['messageContributors'] ?? [] as $claim) {
            foreach ($claim['fields'] as $field) {
                if (! self::validField($field) || isset($fields[$field]) || in_array($field, PluginContributions::RESERVED_MESSAGE_OUTPUT_FIELDS, true)) {
                    throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: message output field');
                }
                $fields[$field] = true;
            }
        }
    }

    private static function validField(mixed $field): bool
    {
        return is_string($field) && $field !== '';
    }

    private static function assertPipelines(CompiledPluginGraph $graph): void
    {
        $operations = CoreOperations::definitions();
        foreach ($graph->operations as $definition) {
            $owner = $graph->operationOwners[$definition->id] ?? null;

            if ($owner === null || ! in_array($owner, $graph->order, true)) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: operation owner');
            }
            $operations[] = OperationChain::forPlugin($definition->id, $owner, $definition->receipts);
        }

        try {
            (new PipelineCompiler)->compile($operations, $graph->stages,
                array_values(array_unique([...array_column(Capability::cases(), 'value'), ...$graph->capabilityIds()])),
                stageOwners: $graph->stageOwners);
        } catch (InvalidPipelineException $exception) {
            $problems = $exception->problems();

            if ($problems !== []) {
                throw InvalidPluginGraphException::fromProblems($problems);
            }

            throw $exception;
        }
    }

    private static function assertCompiledContributions(CompiledPluginGraph $graph): void
    {
        if ($graph->pluginClasses === [] && $graph->registrations === []) {
            return;
        }

        if (array_keys($graph->registrations) !== $graph->order || array_keys($graph->pluginClasses) !== $graph->order
            || array_intersect($graph->order, $graph->disabled) !== []) {
            throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: registration owners');
        }
        $enabled = [];
        $problems = [];
        $checks = new ContributionChecks($problems);
        foreach ($graph->registrations as $owner => $declarations) {
            $class = $graph->pluginClasses[$owner];

            if (! is_a($class, ExtensionPlugin::class, true)) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: declaring plugin');
            }
            $checks->registerOwner($owner, $class);
            $enabled[$owner] = ['class' => $class,
                'manifest' => new PluginManifest($owner, $graph->resourceRoots[$owner] ?? null, $graph->databases[$owner] ?? []),
                'declarations' => $declarations];
        }
        $identities = new IdentityCompiler($checks)->compile($enabled);
        foreach ($graph->installedHttp as $owner => $node) {
            if ($node['manifest']->id !== $owner || (! in_array($owner, $graph->order, true) && ! in_array($owner, $graph->disabled, true))
                || (isset($enabled[$owner]) && serialize($node['declarations']['routeGroups']) !== serialize($enabled[$owner]['declarations']['routeGroups'] ?? []))) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: installed HTTP declarations');
            }
        }
        $contributions = new HttpCompiler($checks)->compile($enabled, $graph->installedHttp === [] ? null : $graph->installedHttp);
        foreach ([new ConfigSchemaCompiler($checks), new OperationsStagesCompiler($checks), new ChannelsCompiler($checks), new CapabilitiesDriversCompiler($checks), new DiagnosticsCompiler($checks), new DeliveryCompiler($checks), new ContentCompiler($checks)] as $compiler) {
            $contributions = [...$contributions, ...$compiler->compile($enabled)];
        }

        if ($problems !== [] || serialize($identities) !== serialize($graph->identities)) {
            throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: identity declarations');
        }
        $materialized = get_object_vars($graph);
        foreach ($contributions as $field => $value) {
            if (serialize($value) !== serialize($materialized[$field])) {
                throw new LogicException('PLUGIN_CACHE_GRAPH_INVALID: '.$field);
            }
        }
    }
}
