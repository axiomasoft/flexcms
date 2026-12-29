<?php

declare(strict_types=1);

namespace Chatom\Capabilities\Internal\Services;

use Chatom\Capabilities\Contracts\CapabilityEvaluator;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Pure compile-time capability map. No database or network.
 */
#[Internal]
final class CapabilityCompiler
{
    public static function assertMessageFiles(SpaceRegistry $spaces, CompiledPluginGraph $plugins): void
    {
        if ($plugins->messageFiles !== null) {
            return;
        }

        $problems = [];

        foreach ($spaces->all() as $id => $space) {
            if ($space->featureEnabled(Capability::Attachments->value)) {
                $problems[] = "CAP-FILES-002 [{$id}] attachments are enabled but no message file provider is registered. Register a MessageFileSource via PluginRegistrar::messageFiles() (a plugin that provides message files) and bind the file model of the space, or disable the attachments feature for this space.";
            }
        }

        if ($problems !== []) {
            throw InvalidConfigurationException::fromProblems($problems);
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<CapabilityDefinition>  $definitions  plugin capabilities (graph)
     */
    public static function compile(SpaceRegistry $spaces, NodeRegistry $nodes, array $config, array $definitions = []): CapabilityRegistry
    {
        $compiled = [];

        foreach ($spaces->all() as $id => $space) {
            $compiled[$id] = self::forSpace(
                spaceId: $id,
                space: $space,
                nodes: $nodes,
                config: $config,
                definitions: $definitions,
            );
        }

        $registry = new CapabilityRegistry($compiled);
        self::assertNoMisconfigured($registry);

        return $registry;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<CapabilityDefinition>  $definitions
     */
    public static function forSpace(
        string $spaceId,
        Space $space,
        NodeRegistry $nodes,
        array $config,
        array $definitions = [],
    ): SpaceCapabilities {
        $states = [
            Capability::Reactions->value => self::featureBacked(
                space: $space,
                feature: 'reactions',
                modelKey: 'reaction',
                config: $config,
            ),
            Capability::Pins->value => self::featureBacked(
                space: $space,
                feature: 'pins',
                modelKey: 'pin',
                config: $config,
            ),
            Capability::ExtensionChildStorage->value => self::extensionChildStorage(nodes: $nodes),
            // The files of messages are core vocabulary; without a provider the capability is absent (a plugin definition decides it).
            Capability::Attachments->value => self::evaluated(Capability::Attachments, $space, $config),
        ];
        $plugins = [];
        foreach ($definitions as $definition) {
            $plugins[$definition->id] = $definition;
        }
        ksort($plugins, SORT_STRING);

        // A plugin capability definition decides the state of its id (a core optional capability or a new one).
        foreach ($plugins as $id => $definition) {
            $states[$id] = self::evaluated($id, $space, $config, $definition);
        }

        return new SpaceCapabilities(spaceId: $spaceId, states: $states);
    }

    /**
     * Without a plugin definition the capability is absent (or disabled with its feature); with one, its evaluator
     * decides, or it is enabled while the space feature is on.
     *
     * @param  array<string, mixed>  $config
     */
    private static function evaluated(Capability|string $capability, Space $space, array $config, ?CapabilityDefinition $definition = null): CapabilityState
    {
        $id = $capability instanceof Capability ? $capability->value : $capability;

        if ($definition?->evaluator !== null) {
            $evaluator = Values::makeAs(app(), $definition->evaluator, CapabilityEvaluator::class);

            return $evaluator->state($space, $config);
        }

        if (! $space->featureEnabled($id)) {
            return CapabilityState::Disabled;
        }

        return $definition instanceof CapabilityDefinition ? CapabilityState::Enabled : CapabilityState::Absent;
    }

    public static function assertNoMisconfigured(CapabilityRegistry $registry): void
    {
        foreach ($registry->all() as $spaceId => $capabilities) {
            foreach ($capabilities->all() as $name => $state) {
                if ($state === CapabilityState::Misconfigured) {
                    throw InvalidConfigurationException::forMessage(
                        "Space [{$spaceId}] capability [{$name}] is misconfigured for this generation.",
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    /**
     * @param  array<string, mixed>  $config
     */
    private static function featureBacked(
        Space $space,
        string $feature,
        string $modelKey,
        array $config,
    ): CapabilityState {
        if (! $space->featureEnabled($feature)) {
            return CapabilityState::Disabled;
        }

        return self::modelConfigured(modelKey: $modelKey, config: $config)
            ? CapabilityState::Enabled
            : CapabilityState::Misconfigured;
    }

    private static function extensionChildStorage(NodeRegistry $nodes): CapabilityState
    {
        foreach ($nodes->all() as $definition) {
            if (! $definition->usesChildState()) {
                continue;
            }

            if ($definition->stateStore !== null && is_a($definition->stateStore, NodeStateStore::class, true)) {
                return CapabilityState::Enabled;
            }

            return CapabilityState::Misconfigured;
        }

        return CapabilityState::Disabled;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function modelConfigured(string $modelKey, array $config): bool
    {
        $models = is_array($config['models'] ?? null) ? $config['models'] : [];
        $class = $models[$modelKey] ?? null;

        return is_string($class) && $class !== '' && class_exists($class);
    }
}
