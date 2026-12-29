<?php

declare(strict_types=1);

namespace Chatom\Documents;

use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Contracts\NodeUpgrader;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A versioned document node a plugin contributes with PluginRegistrar::node(): scalars, enums and class names only,
 * so it survives the definitions cache. Nothing is validated here — the plugin graph compiler reports every problem
 * of every definition at once.
 *
 *     NodeDefinition::make('acme.badge')
 *         ->version(2)
 *         ->codec(BadgeCodec::class)
 *         ->upgraders(BadgeV1ToV2::class);
 *
 * `upgraders` lists one step per past version in order (v1→v2, v2→v3 …). Old stored data is upgraded lazily when it
 * is read or edited; `chatom:nodes:upgrade` upgrades it eagerly.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class NodeDefinition
{
    /**
     * @param  string  $slug  `vendor.kind`, e.g. acme.badge
     * @param  class-string<NodeCodec>|null  $codec  null: the node carries no typed payload
     * @param  list<class-string<NodeUpgrader>>  $upgraders  ordered: v1→v2, v2→v3 …
     * @param  class-string<ExtensionHandler>|null  $handler  owner action handler
     * @param  string|null  $schemaComponent  id of the SchemaComponent of the same plugin that creates the child table
     * @param  class-string<NodeStateStore>|null  $stateStore  owner child-state store
     */
    public function __construct(
        public string $slug,
        public int $version = 1,
        public ?string $codec = null,
        public array $upgraders = [],
        public NodeKind $kind = NodeKind::Block,
        public NodeStorage $storage = NodeStorage::Inline,
        public ReferencePolicy $reference = ReferencePolicy::Snapshot,
        public ?string $handler = null,
        public ?string $schemaComponent = null,
        public ?string $stateStore = null,
    ) {}

    public static function make(string $slug): self
    {
        return new self($slug);
    }

    public function version(int $version): self
    {
        return $this->with(version: $version);
    }

    /** @param  class-string<NodeCodec>  $codec */
    public function codec(string $codec): self
    {
        return $this->with(codec: $codec);
    }

    /** @param  class-string<NodeUpgrader>  ...$upgraders */
    public function upgraders(string ...$upgraders): self
    {
        return $this->with(upgraders: array_values($upgraders));
    }

    public function kind(NodeKind $kind): self
    {
        return $this->with(kind: $kind);
    }

    /**
     * @param  string|null  $schemaComponent  id of the plugin's SchemaComponent; required for NodeStorage::ChildState, forbidden otherwise
     */
    public function storage(NodeStorage $storage, ?string $schemaComponent = null): self
    {
        return new self(
            $this->slug, $this->version, $this->codec, $this->upgraders, $this->kind, $storage, $this->reference,
            $this->handler, $schemaComponent,
            $this->stateStore,
        );
    }

    public function reference(ReferencePolicy $policy): self
    {
        return $this->with(reference: $policy);
    }

    /** @param class-string<NodeStateStore> $store */
    public function stateStore(string $store, string $schemaComponent): self
    {
        return new self(
            $this->slug, $this->version, $this->codec, $this->upgraders, $this->kind, NodeStorage::ChildState,
            $this->reference, $this->handler, $schemaComponent, $store,
        );
    }

    /** @param  class-string<ExtensionHandler>  $handler */
    public function interactive(string $handler): self
    {
        return $this->with(handler: $handler);
    }

    public function isInteractive(): bool
    {
        return $this->handler !== null;
    }

    public function hasCodec(): bool
    {
        return $this->codec !== null;
    }

    public function usesChildState(): bool
    {
        return $this->storage === NodeStorage::ChildState;
    }

    /**
     * @param  class-string<NodeCodec>|null  $codec
     * @param  class-string<ExtensionHandler>|null  $handler
     * @param  list<class-string<NodeUpgrader>>|null  $upgraders
     */
    private function with(
        ?int $version = null,
        ?string $codec = null,
        ?array $upgraders = null,
        ?NodeKind $kind = null,
        ?ReferencePolicy $reference = null,
        ?string $handler = null,
    ): self {
        return new self(
            $this->slug,
            $version ?? $this->version,
            $codec ?? $this->codec,
            $upgraders ?? $this->upgraders,
            $kind ?? $this->kind,
            $this->storage,
            $reference ?? $this->reference,
            $handler ?? $this->handler,
            $this->schemaComponent,
            $this->stateStore,
        );
    }
}
