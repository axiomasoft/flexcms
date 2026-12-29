<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Contracts\ProjectsPublicNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Support\Internal\Values;
use LogicException;
use Packman\Attributes\Internal;

/** Shared projection only; never writes a projected document back to storage. */
#[Internal]
final class PublicDocumentProjection
{
    /** @var array<string, ?ProjectsPublicNode> */
    private array $projectors = [];

    public function __construct(private readonly NodeRegistry $nodes) {}

    public function document(MessageDocument $document): MessageDocument
    {
        $changed = false;
        $content = $this->walk($document->content, $changed);

        return $changed ? new MessageDocument($document->schemaVersion, $content) : $document;
    }

    /** @param list<ResolvedExtension> $nodes
     * @return list<ResolvedExtension>
     */
    public function resolved(array $nodes, MessageDocument $canonical): array
    {
        if ($nodes === []) {
            return [];
        }

        $attrs = [];
        foreach ($canonical->extensionNodes() as $node) {
            $safe = $this->attributes($node);

            if ($safe !== null) {
                $attrs[$safe['instanceId']] = $safe;
            }
        }

        return array_map(static function (ResolvedExtension $node) use ($attrs): ResolvedExtension {
            $safe = $attrs[$node->instanceId] ?? null;

            return $safe === null ? $node : new ResolvedExtension($node->type, $safe['version'], $node->instanceId,
                $safe['fallbackText'], $safe['data'], $node->status, $node->reason);
        }, $nodes);
    }

    /** @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function walk(array $nodes, bool &$changed): array
    {
        $result = null;

        foreach ($nodes as $index => $node) {
            $attrs = $node['attrs'] ?? null;
            $safe = ($node['type'] ?? null) === 'extension' && is_array($attrs) ? $this->attributes(Values::record($attrs)) : null;

            if ($safe !== null) {
                if ($safe['ext'] !== ($attrs['ext'] ?? null) || $safe['instanceId'] !== ($attrs['instanceId'] ?? null)) {
                    throw new LogicException('PUBLIC_NODE_IDENTITY_CHANGED');
                }
                $result ??= $nodes;
                $result[$index] = ['type' => 'extension', 'attrs' => $safe];
                $changed = true;
            } elseif (is_array($node['content'] ?? null)) {
                $childChanged = false;
                $children = $this->walkChild($node['content'], $childChanged);

                if ($childChanged) {
                    $result ??= $nodes;
                    $result[$index]['content'] = $children;
                    $changed = true;
                }
            }
        }

        return $result ?? $nodes;
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function walkChild(array $nodes, bool &$changed): array
    {
        $result = null;
        $pos = 0;

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                $pos++;

                continue;
            }

            $attrs = $node['attrs'] ?? null;
            $safe = ($node['type'] ?? null) === 'extension' && is_array($attrs) ? $this->attributes(Values::record($attrs)) : null;

            if ($safe !== null) {
                if ($safe['ext'] !== ($attrs['ext'] ?? null) || $safe['instanceId'] !== ($attrs['instanceId'] ?? null)) {
                    throw new LogicException('PUBLIC_NODE_IDENTITY_CHANGED');
                }
                $result ??= array_map(Values::record(...), array_values($nodes));
                $result[$pos] = ['type' => 'extension', 'attrs' => $safe];
                $changed = true;
            } elseif (is_array($node['content'] ?? null)) {
                $childChanged = false;
                $children = $this->walkChild($node['content'], $childChanged);

                if ($childChanged) {
                    $result ??= array_map(Values::record(...), array_values($nodes));
                    $result[$pos]['content'] = $children;
                    $changed = true;
                }
            }

            $pos++;
        }

        return $result ?? [];
    }

    private function projector(mixed $slug): ?ProjectsPublicNode
    {
        if (! is_string($slug)) {
            return null;
        }

        if (array_key_exists($slug, $this->projectors)) {
            return $this->projectors[$slug];
        }

        if (! $this->nodes->has($slug)) {
            return null;
        }
        $codec = $this->nodes->get($slug)->codec;

        return $this->projectors[$slug] = $codec !== null && is_a($codec, ProjectsPublicNode::class, true) ? new $codec : null;
    }

    /** @param array<string, mixed> $attrs
     * @return array{ext: string, instanceId: string, version: int, fallbackText: string, data: array<string, mixed>}|null
     */
    private function attributes(array $attrs): ?array
    {
        $projector = $this->projector($attrs['ext'] ?? null);

        if ($projector instanceof ProjectsPublicNode) {
            return $projector->publicAttributes($attrs);
        }

        // A persisted opt-in survives plugin disable/removal: an unknown node is preserved in storage, private on egress.
        if (($attrs['disclosure'] ?? null) !== 'owner') {
            return null;
        }

        return ['ext' => is_string($attrs['ext'] ?? null) ? $attrs['ext'] : '',
            'instanceId' => is_string($attrs['instanceId'] ?? null) ? $attrs['instanceId'] : '',
            'version' => is_int($attrs['version'] ?? null) ? $attrs['version'] : 1,
            'fallbackText' => '[Reference]', 'data' => []];
    }
}
