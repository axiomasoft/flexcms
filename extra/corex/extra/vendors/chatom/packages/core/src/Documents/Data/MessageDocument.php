<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Documents\Internal\Services\MentionTarget;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Packman\Attributes\Api;

/**
 * The canonical chatom message body: a ProseMirror/TipTap-compatible JSON
 * document. A value object wrapping the already-decoded node tree, kept
 * deliberately lossless — unknown node types are PRESERVED here (only the
 * DocumentValidator gates what a client may SEND). The plaintext projection used
 * for search/notifications/fallback is derived via PlainTextRenderer.
 *
 * Shape:
 *   { "schemaVersion": 1, "type": "doc", "content": [ <block node>, ... ] }
 *
 * Core stays illuminate/* only: this is a hand-rolled final readonly DTO, like
 * readonly DTOs — no spatie/laravel-data.
 */
#[Api(since: '1.0')]
final readonly class MessageDocument
{
    /** @var array<int, array<string, mixed>> */
    public array $content;

    /**
     * The current chatom document schema version. Bumped when the node set or
     * attribute contract changes incompatibly; readers branch on it.
     */
    public const int SCHEMA_VERSION = 1;

    /**
     * @param  array<int, array<string, mixed>>  $content  the ordered block nodes
     */
    public function __construct(
        public int $schemaVersion,
        array $content,
    ) {
        $this->content = array_map(ImmutableJson::object(...), $content);
    }

    /**
     * Hydrate from a decoded document array. Lossless: the node tree is taken
     * as-is (unknown nodes preserved). Only the top-level envelope shape is
     * checked — deep validation is DocumentValidator's job at the write boundary.
     *
     * @param  array<string, mixed>  $document
     */
    public static function fromArray(array $document): self
    {
        if (($document['type'] ?? null) !== 'doc') {
            throw new MessageRejectedException(
                reason: RejectionCode::ContentInvalid,
                message: 'A chatom document must have a top-level type of "doc".',
            );
        }

        $content = [];
        foreach (is_array($document['content'] ?? null) ? $document['content'] : [] as $block) {
            if (! is_array($block) || ($block !== [] && array_is_list($block))) {
                throw new MessageRejectedException(
                    reason: RejectionCode::ContentInvalid,
                    message: 'A chatom document block must be a JSON object.',
                );
            }

            /** @var array<string, mixed> $block */
            $content[] = $block;
        }

        $schemaVersion = $document['schemaVersion'] ?? self::SCHEMA_VERSION;

        return new self(
            schemaVersion: is_int($schemaVersion) ? $schemaVersion : self::SCHEMA_VERSION,
            content: $content,
        );
    }

    /**
     * Wrap a plain string into a single-paragraph document. An empty string yields an empty doc.
     */
    public static function fromPlainText(string $text): self
    {
        $text = trim($text);

        if ($text === '') {
            return new self(schemaVersion: self::SCHEMA_VERSION, content: []);
        }

        return new self(
            schemaVersion: self::SCHEMA_VERSION,
            content: [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => $text],
                    ],
                ],
            ],
        );
    }

    /**
     * The document as a plain decoded array, ready to persist to the `content`
     * jsonb column. The envelope is reconstructed losslessly from the VO.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schemaVersion' => $this->schemaVersion,
            'type' => 'doc',
            'content' => $this->content,
        ];
    }

    /**
     * Whether the document carries no renderable nodes (an empty doc). Used to
     * decide whether a send is "content-bearing" alongside contributed content.
     */
    public function isEmpty(): bool
    {
        return $this->content === [];
    }

    /**
     * The distinct actors the document mentions, in document order: one per `mention` node, typed by its
     * `attrs.actorType` and identified by `attrs.actorId`; a node stored with `attrs.userId` alone is a mention of a
     * `user` (the historical meaning, never the host's current default type). Mentions come only from these structured
     * nodes; `@name` text is never parsed. A node without a usable target is skipped here
     * because the document validator already rejects it on write.
     *
     * @return list<ActorRef>
     */
    public function mentions(): array
    {
        $mentions = [];

        $this->collectMentions(nodes: $this->content, into: $mentions);

        return array_values($mentions);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<string, ActorRef>  $into  keyed by "type:id" to keep the first occurrence only
     */
    private function collectMentions(array $nodes, array &$into): void
    {
        foreach ($nodes as $node) {
            if (($node['type'] ?? null) === 'mention') {
                /** @var array<string, mixed> $attrs */
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $ref = MentionTarget::of($attrs);

                // A node without a usable target is skipped: the validator refuses it on write.
                if ($ref instanceof ActorRef) {
                    $into[(string) $ref] ??= $ref;
                }
            }

            if (is_array($node['content'] ?? null)) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $node['content'];
                $this->collectMentions(nodes: $children, into: $into);
            }
        }
    }

    /**
     * Every `extension` node carried by the document, in document order. Each entry
     * is the node's raw `attrs` array enriched only by an always-present `ext`
     * (slug) key — exactly what PersistExtensionNodeState needs to resolve a definition and
     * what MessageResource needs to build the resolved nodes[] companion.
     * Mirrors mentions(): a single walk over the (already-validated on write,
     * loss­lessly preserved on read) node tree, descending into every node's
     * children so a block-OR-inline extension node is found wherever it sits.
     *
     * @return array<int, array<string, mixed>>
     */
    public function extensionNodes(): array
    {
        $nodes = [];

        $this->collectExtensionNodes(nodes: $this->content, into: $nodes);

        return $nodes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $into
     */
    private function collectExtensionNodes(array $nodes, array &$into): void
    {
        foreach ($nodes as $node) {
            if (($node['type'] ?? null) === 'extension') {
                /** @var array<string, mixed> $attrs */
                $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
                $into[] = $attrs;
            }

            if (is_array($node['content'] ?? null)) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $node['content'];
                $this->collectExtensionNodes(nodes: $children, into: $into);
            }
        }
    }
}
