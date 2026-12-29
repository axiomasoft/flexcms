<?php

declare(strict_types=1);

namespace Chatom\Documents\Testing;

use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\NodeDefinition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Compatible view of registry objects returned by the shipped fixture helpers. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface NodeRegistryView
{
    public function with(NodeDefinition ...$definitions): self;

    public function has(string $slug): bool;

    public function get(string $slug): NodeDefinition;

    public function isEmpty(): bool;

    /** @return array<string, NodeDefinition> */
    public function all(): array;

    public function hasPayload(NodeDefinition $definition): bool;

    /** @param array<string, mixed> $data */
    public function decode(NodeDefinition $definition, array $data): ?MessageNodePayload;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upgrade(NodeDefinition $definition, int $from, array $data): array;
}
