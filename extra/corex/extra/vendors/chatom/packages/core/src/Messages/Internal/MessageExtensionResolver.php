<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Documents\Contracts\NodeStateStore;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\Data\NodeStanding;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\NodeVersioning;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Read-only evaluator that builds the unified resolved nodes[] companion for
 * the read surface. It walks each message's `content` document, and for
 * every `extension` node produces a ResolvedExtension keyed by the node's
 * instanceId: a render-only node passes its own attrs.data through, while a
 * stateful (storage:child_table) node has the kind's child-row `data` MERGED on
 * top of the node snapshot.
 *
 * It is a Service-layer evaluator: it persists nothing and accepts no Request.
 *
 * N+1 avoidance: resolveMany() collects the messages that reference each stateful
 * kind across ALL the visible messages, then loads the child rows in ONE query per
 * referenced child-model class (a whereIn over message_id, space-scoped), and groups
 * them by (message_id, instance_id) in memory — so a 50-message history page costs
 * one extra query per stateful kind it actually shows, and none for plain messages.
 */
#[Internal]
final readonly class MessageExtensionResolver
{
    private NodeVersioning $versioning;

    public function __construct(
        private NodeRegistry $nodes,
        private CapabilityRegistry $capabilities,
        private ?Container $container = null,
    ) {
        $this->versioning = new NodeVersioning($nodes);
    }

    /**
     * Resolve the nodes[] for a single message (a one-message batch).
     *
     * @return list<ResolvedExtension>
     */
    public function resolve(Message $message, ?string $space = null, ?MessageDocument $document = null): array
    {
        $key = $this->key($message);
        $documents = $document instanceof MessageDocument ? [$key => $document] : [];

        return $this->resolveMany(messages: [$message], space: $space, documents: $documents)[$key] ?? [];
    }

    /**
     * Resolve the nodes[] for many messages at once, batch-loading every
     * stateful kind's child rows to avoid N+1.
     *
     * @param  iterable<int, Message>  $messages
     * @param  array<array-key, MessageDocument>  $documents  Optional pre-parsed canonical documents keyed by message key
     * @return array<array-key, list<ResolvedExtension>> message key (a bigint key is an int) => resolved nodes
     */
    public function resolveMany(iterable $messages, ?string $space = null, array $documents = []): array
    {
        $messages = $this->index(messages: $messages);

        if ($messages === []) {
            return [];
        }

        $nodes = [];
        $hasNodes = false;

        foreach ($messages as $key => $message) {
            $document = $documents[$key] ?? $this->document(message: $message);
            $extNodes = $document?->extensionNodes() ?? [];
            $nodes[$key] = $extNodes;
            if ($extNodes !== []) {
                $hasNodes = true;
            }
        }

        if (! $hasNodes) {
            return array_fill_keys(array_keys($nodes), []);
        }

        /** @var array<array-key, list<array{slug: string, instanceId: string, fallback: ?string, standing: NodeStanding}>> $parsed */
        $parsed = [];
        foreach ($nodes as $key => $attrsList) {
            $parsed[$key] = [];
            foreach ($attrsList as $attrs) {
                $slug = $attrs['ext'] ?? null;
                $instanceId = $attrs['instanceId'] ?? null;

                if (! is_string($slug) || $slug === '' || ! is_string($instanceId) || $instanceId === '') {
                    continue;
                }

                $parsed[$key][] = [
                    'slug' => $slug,
                    'instanceId' => $instanceId,
                    'fallback' => is_string($attrs['fallbackText'] ?? null) ? $attrs['fallbackText'] : null,
                    'standing' => $this->versioning->standing($attrs),
                ];
            }
        }

        $state = $this->loadOwnedState($parsed, SpaceId::from($space ?? 'default'));

        $resolved = [];

        foreach ($parsed as $key => $entries) {
            // A bigint key comes back from the array as an int.
            $resolved[$key] = $this->resolveNodes(entries: $entries, key: (string) $key, state: $state);
        }

        return $resolved;
    }

    /**
     * @param  list<array{slug: string, instanceId: string, fallback: ?string, standing: NodeStanding}>  $entries
     * @param  array<string, array<string, array<string, mixed>>>  $state  childModel => "{messageKey}\0{instanceId}" => data
     * @return list<ResolvedExtension>
     */
    private function resolveNodes(array $entries, string $key, array $state): array
    {
        $resolved = [];

        foreach ($entries as $entry) {
            $standing = $entry['standing'];
            // An unknown node is opaque: its stored data is shown untouched, with no child state merged over it.
            $data = $standing->known()
                ? $this->mergeChildState(
                    slug: $entry['slug'],
                    nodeData: $standing->data,
                    messageKey: $key,
                    instanceId: $entry['instanceId'],
                    state: $state,
                )
                : $standing->data;

            $resolved[] = new ResolvedExtension(
                type: $entry['slug'],
                version: $standing->version,
                instanceId: $entry['instanceId'],
                fallbackText: $entry['fallback'],
                data: $data,
                status: $standing->status,
                reason: $standing->reason,
            );
        }

        return $resolved;
    }

    /**
     * Merge the stateful child-row `data` over the node snapshot for a child_table
     * kind; a render-only kind keeps its node data unchanged.
     *
     * @param  array<string, mixed>  $nodeData
     * @param  array<string, array<string, array<string, mixed>>>  $state
     * @return array<string, mixed>
     */
    private function mergeChildState(string $slug, array $nodeData, string $messageKey, string $instanceId, array $state): array
    {
        if (! $this->nodes->has($slug)) {
            return $nodeData;
        }

        $definition = $this->nodes->get($slug);

        if (! $definition->usesChildState()) {
            return $nodeData;
        }

        if ($definition->stateStore !== null) {
            $rowData = $state['store:'.$definition->stateStore][$messageKey."\0".$slug."\0".$instanceId] ?? null;

            return is_array($rowData) ? [...$nodeData, ...$rowData] : $nodeData;
        }

        return $nodeData;
    }

    /**
     * One owner batch across all its slugs, chunked by references rather than by message or instance.
     *
     * @param  array<array-key, list<array{slug: string, instanceId: string, fallback: ?string, standing: NodeStanding}>>  $parsed
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function loadOwnedState(array $parsed, SpaceId $space): array
    {
        if (! $this->capabilities->forSpace($space->value)->allowsRead(Capability::ExtensionChildStorage)) {
            return [];
        }
        $groups = [];
        foreach ($parsed as $message => $entries) {
            foreach ($entries as $entry) {
                $slug = $entry['slug'];

                if (! $this->nodes->has($slug) || ! $entry['standing']->known()) {
                    continue;
                }
                $definition = $this->nodes->get($slug);

                if (! $definition->usesChildState() || $definition->stateStore === null) {
                    continue;
                }
                $reference = new NodeStateReference(MessageId::from($message), $slug, $entry['instanceId']);
                $identity = $reference->message->value."\0".$slug."\0".$reference->instanceId;
                $groups[$definition->stateStore][$identity] = $reference;
            }
        }
        $state = [];
        foreach ($groups as $class => $references) {
            $store = $this->container instanceof Container ? $this->container->make($class) : resolve($class);

            if (! $store instanceof NodeStateStore) {
                throw new LogicException('Registered child-state owner must implement NodeStateStore.');
            }
            foreach (array_chunk($references, 500, true) as $chunk) {
                $seen = [];
                foreach ($store->readMany(new NodeStateReadBatch($space, array_values($chunk))) as $snapshot) {
                    $snapshot = $this->ownerSnapshot($snapshot);
                    $ref = $snapshot->reference;
                    $identity = $ref->message->value."\0".$ref->nodeSlug."\0".$ref->instanceId;

                    if (! isset($chunk[$identity]) || isset($seen[$identity])) {
                        throw new LogicException('Owner returned a duplicate or foreign child-state reference.');
                    }
                    $seen[$identity] = true;

                    if ($snapshot->version === $this->nodes->get($ref->nodeSlug)->version) {
                        $state['store:'.$class][$identity] = $snapshot->data;
                    }
                }
            }
        }

        return $state;
    }

    private function ownerSnapshot(mixed $snapshot): NodeStateSnapshot
    {
        if (! $snapshot instanceof NodeStateSnapshot) {
            throw new LogicException('Owner returned a mutable or invalid child-state result.');
        }

        return $snapshot;
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @return array<array-key, Message>
     */
    private function index(iterable $messages): array
    {
        $indexed = [];

        foreach ($messages as $message) {
            $indexed[$this->key($message)] = $message;
        }

        return $indexed;
    }

    private function document(Message $message): ?MessageDocument
    {
        $content = $message->content;

        if (! is_array($content)) {
            return null;
        }

        return MessageDocument::fromArray($content);
    }

    private function key(Message $message): string
    {
        return Values::string($message->getKey());
    }
}
