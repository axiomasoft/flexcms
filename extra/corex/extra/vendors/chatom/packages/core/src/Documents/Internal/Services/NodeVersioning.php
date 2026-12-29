<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\Internal\Data\NodeStanding;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * The version policy of stored extension nodes: a node of an older version is upgraded lazily through its
 * upgrade chain; a node of a newer version or of an unregistered/disabled slug is opaque — shown as `unknown` and
 * never rewritten. Pure: it reads nothing but the registry and the node.
 *
 * @internal
 */
#[Internal]
final readonly class NodeVersioning
{
    public function __construct(private NodeRegistry $nodes) {}

    /**
     * @param  array<string, mixed>  $attrs  the `attrs` of an `extension` node
     */
    public function standing(array $attrs): NodeStanding
    {
        $slug = is_string($attrs['ext'] ?? null) ? $attrs['ext'] : '';
        $version = is_int($attrs['version'] ?? null) ? $attrs['version'] : 1;
        /** @var array<string, mixed> $data */
        $data = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

        if (! $this->nodes->has($slug)) {
            return new NodeStanding('unknown', 'unregistered', $version, $data);
        }
        $definition = $this->nodes->get($slug);

        if ($version < 1) {
            return new NodeStanding('unknown', 'invalid_version', $version, $data);
        }

        if ($version > $definition->version) {
            return new NodeStanding('unknown', 'future_version', $version, $data);
        }

        if ($version === $definition->version) {
            return new NodeStanding('ok', null, $version, $data);
        }

        try {
            return new NodeStanding('ok', null, $definition->version, $this->nodes->upgrade($definition, $version, $data), upgraded: true);
        } catch (NodePayloadException) {
            return new NodeStanding('unknown', 'upgrade_failed', $version, $data);
        }
    }

    /**
     * Upgrade every outdated known node of the document (only those of slug `$only` when given) in place of the
     * stored attrs. A node that cannot be upgraded is left as stored and its slug reported, so the caller decides
     * (the edit path rejects, the eager command skips the message).
     *
     * @return array{0: MessageDocument, 1: list<string>, 2: list<array<string, mixed>>} the document (the same instance
     *                                                                                   when nothing changed), the failed slugs and the upgraded attrs
     */
    public function upgradeDocument(MessageDocument $document, ?string $only = null): array
    {
        $changed = false;
        $failed = $upgraded = [];
        $content = $this->walk($document->content, $only, $changed, $failed, $upgraded);

        return [$changed ? new MessageDocument($document->schemaVersion, $content) : $document, $failed, $upgraded];
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  list<string>  $failed
     * @param  list<array<string, mixed>>  $upgraded
     * @return array<int, array<string, mixed>>
     */
    private function walk(array $nodes, ?string $only, bool &$changed, array &$failed, array &$upgraded): array
    {
        foreach ($nodes as $index => $node) {
            if (($node['type'] ?? null) === 'extension' && is_array($node['attrs'] ?? null) && ($only === null || ($node['attrs']['ext'] ?? null) === $only)) {
                $standing = $this->standing(Values::record($node['attrs']));

                if ($standing->upgraded) {
                    $attrs = [...Values::record($node['attrs']), 'version' => $standing->version, 'data' => $standing->data];
                    $nodes[$index]['attrs'] = $attrs;
                    $upgraded[] = $attrs;
                    $changed = true;
                } elseif ($standing->reason === 'upgrade_failed') {
                    $failed[] = Values::string($node['attrs']['ext']);
                }
            }

            if (is_array($node['content'] ?? null)) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $node['content'];
                $nodes[$index]['content'] = $this->walk($children, $only, $changed, $failed, $upgraded);
            }
        }

        return $nodes;
    }
}
