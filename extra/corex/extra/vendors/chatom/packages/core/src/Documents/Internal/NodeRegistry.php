<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\Exceptions\UnknownExtensionException;
use Chatom\Documents\NodeDefinition;
use Chatom\Documents\Testing\NodeRegistryView;
use Chatom\Plugins\Internal\CompiledPluginGraph;
use Packman\Attributes\Internal;
use Throwable;

/**
 * The node definitions of the compiled plugin graph, keyed by slug: the allowlist of document nodes and the source of
 * their codecs and upgrade chains. Immutable and built from the graph, so every consumer reads one truth.
 *
 * @internal
 */
#[Internal]
final readonly class NodeRegistry implements NodeRegistryView
{
    /**
     * @param  array<string, NodeDefinition>  $nodes
     */
    public function __construct(private array $nodes = []) {}

    public static function fromGraph(CompiledPluginGraph $graph): self
    {
        return new self($graph->nodes);
    }

    /** A registry that also knows `$definitions` (a definition of the same slug replaces the registered one). */
    public function with(NodeDefinition ...$definitions): self
    {
        $nodes = $this->nodes;

        foreach ($definitions as $definition) {
            $nodes[$definition->slug] = $definition;
        }

        return new self($nodes);
    }

    public function has(string $slug): bool
    {
        return isset($this->nodes[$slug]);
    }

    /** @throws UnknownExtensionException */
    public function get(string $slug): NodeDefinition
    {
        return $this->nodes[$slug] ?? throw UnknownExtensionException::forMessage("Unknown extension [{$slug}].");
    }

    /** An empty registry means "no registry context": the validator then checks the node shape only. */
    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /** @return array<string, NodeDefinition> */
    public function all(): array
    {
        return $this->nodes;
    }

    /** Whether the node validates a typed payload. */
    public function hasPayload(NodeDefinition $definition): bool
    {
        return $definition->hasCodec();
    }

    /**
     * Decode data of the CURRENT definition version into the typed payload.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws NodePayloadException
     */
    public function decode(NodeDefinition $definition, array $data): ?MessageNodePayload
    {
        return $definition->codec === null ? null : $this->codec($definition->codec)->decode($data);
    }

    /**
     * Run the upgrade chain from `$from` to the current version. Pure: the same data always yields the same result.
     *
     * @param  array<string, mixed>  $data  data at version `$from`
     * @return array<string, mixed> data at the current version
     *
     * @throws NodePayloadException an upgrader failed
     */
    public function upgrade(NodeDefinition $definition, int $from, array $data): array
    {
        for ($version = $from; $version < $definition->version; $version++) {
            $class = $definition->upgraders[$version - 1] ?? null;

            if ($class === null) {
                throw new NodePayloadException('upgrade_chain_incomplete', message: "Node [{$definition->slug}] has no upgrader from version {$version}.");
            }

            try {
                /** @var NodeUpgrader $upgrader */
                $upgrader = new $class;
                $data = $upgrader->upgrade($data);
            } catch (Throwable $exception) {
                throw new NodePayloadException('upgrade_failed', message: "Node [{$definition->slug}] upgrader {$class} failed: {$exception->getMessage()}");
            }
        }

        return $data;
    }

    /** @param  class-string<NodeCodec>  $class */
    private function codec(string $class): NodeCodec
    {
        return new $class;
    }
}
