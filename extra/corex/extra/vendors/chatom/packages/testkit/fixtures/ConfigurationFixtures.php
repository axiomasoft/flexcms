<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\DocumentTesting;
use Chatom\Documents\Testing\NodeRegistryView;
use Chatom\Spaces\Space;
use Chatom\Spaces\Testing\SpaceRegistryView;
use Chatom\Spaces\Testing\SpaceTesting;
use Illuminate\Support\Facades\DB;
use Packman\Config\Contracts\ConfigReader;

/**
 * Run a section factory over a test config and enforce its aggregate diagnostics.
 *
 * @template T of object
 *
 * @param  callable(ConfigReader): T  $factory
 * @param  array<string, mixed>  $values
 * @return T
 */
function compileDefinitionFixture(callable $factory, array $values): object
{
    /** @var T $definition */
    $definition = ChatomConfig::compileFixture($factory, $values);

    return $definition;
}

/** @param array<string, mixed> $values */
function channelTypeFixture(array $values): ChannelTypeDefinition
{
    return compileDefinitionFixture(ChannelTypeDefinition::fromReader(...), $values);
}

/** @param array<string, array<string, mixed>> $values */
function channelTypesFixture(array $values): ChannelTypeRegistry
{
    return ChannelTypeRegistry::withPresets(array_map(channelTypeFixture(...), $values));
}

/** @param  list<NodeDefinition>  $definitions */
function extensionsFixture(array $definitions): NodeRegistryView
{
    return DocumentTesting::nodes($definitions);
}

function materializeSpaceFixture(Space $space): Space
{
    $storage = app(StorageSettings::class);

    /** @var string|null $memberModel */
    $memberModel = config('auth.providers.users.model');

    return $space->materialize($storage->tables, $storage->models,
        app(IdStrategySettings::class)->default->value,
        DB::getDefaultConnection(), $memberModel);
}

function spaceRegistryFixture(SpaceRegistryView $registry, Space $space): SpaceRegistryView
{
    $space = materializeSpaceFixture($space);

    return SpaceTesting::register($registry, $space);
}

function channelTypeRegistryFixture(ChannelTypeRegistry $registry, string $type, ChannelTypeDefinition $definition): ChannelTypeRegistry
{
    return new ChannelTypeRegistry([...$registry->all(), $type => $definition]);
}

function bindExtensionFixture(NodeDefinition $definition): void
{
    DocumentTesting::register($definition);
}
