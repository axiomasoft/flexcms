<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\ContentRejection;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * The write-boundary gate for a chatom message document (security canon).
 * It walks the node tree and rejects anything outside the v1 allowlist with a
 * precise per-field reason — node types, marks, link protocols and the shape of
 * an extension node. Validation is strict: a client may only SEND a document
 * built from the registered node set (unknown nodes are preserved by
 * MessageDocument but never accepted on write).
 *
 * Validation is TOTAL: every node reached anywhere in the tree passes through
 * type + attrs + children validation — there is no branch that stops descending
 * while children remain. Leaf/atom inline nodes (text, mention, emoji, the
 * inline extension) may NOT carry a `content` array; `link` is the one inline
 * node that may contain inline children, and each child is recursed into and
 * validated as an inline node. So a `javascript:` link or an unknown node nested
 * under any inline node is rejected, never persisted verbatim.
 *
 * The walk also counts every visited node and tracks nesting depth, rejecting
 * once the configured node ceiling OR the depth ceiling is crossed (DoS guard +
 * a client-parity cap), both folded into this single traversal rather than a
 * separate O(N) pass.
 *
 * Extension nodes are gated against the NodeRegistry (the slug allowlist):
 * a doc may only carry a REGISTERED extension slug at its current version, and
 * when the definition declares a codec the node's `data` is decoded and run
 * through the payload's rules(). The registry is optional — constructed without
 * one (a minimal/unit context) the validator degrades to the shape-only check;
 * in the app it is always injected.
 *
 * Send and edit differ only in how stored nodes are treated: a send must
 * carry current versions of registered nodes; an edit upgrades outdated nodes
 * through their upgrade chain and may carry an unknown node only unchanged.
 */
#[Internal]
final readonly class DocumentValidator
{
    /**
     * Block-level node types permitted at the document root and as block
     * children. `extension` is block-or-inline, validated by shape (see below).
     */
    private const array BLOCK_NODES = ['paragraph', 'extension'];

    /**
     * Inline node types permitted inside a block's content array.
     */
    private const array INLINE_NODES = ['text', 'mention', 'link', 'emoji', 'extension'];

    /**
     * Inline marks permitted on a `text` node.
     */
    private const array ALLOWED_MARKS = ['bold', 'italic', 'code'];

    /**
     * URL schemes a `link` node may target. Anything else (javascript:, data:,
     * file:, …) is rejected at the write boundary — never rendered.
     */
    private const array ALLOWED_LINK_PROTOCOLS = ['http', 'https', 'mailto'];

    private ExtensionNodeValidator $nodeValidator;

    /**
     * The extension-node allowlist + payload-rule source. Optional: a null or
     * empty registry means "no registry context" and the extension check falls
     * back to the shape-only seam (instanceId/version/fallbackText present).
     */
    public function __construct(
        private MessageLimits $limits,
        private ?NodeRegistry $nodes = null,
    ) {
        $this->nodeValidator = new ExtensionNodeValidator($nodes);
    }

    /**
     * Validate the whole document, throwing MessageRejectedException on the first
     * violation. A valid document passes silently. The walk also counts every
     * visited node and rejects past the configured node ceiling (folded into this
     * single traversal — no extra pass).
     */
    public function validate(MessageDocument $document, ?MessageLimits $limits = null): void
    {
        $this->walk(document: $document, editing: false, stored: null, limits: $limits ?? $this->limits);
    }

    /**
     * Validate an edited document: outdated registered nodes are upgraded through their upgrade chain, and the
     * returned document is the one to persist (the same instance when nothing was upgraded). An unknown node is
     * accepted only when the stored document carried it with the same instanceId and identical attrs.
     *
     * @throws MessageRejectedException
     */
    public function validateEdit(MessageDocument $document, ?MessageDocument $stored = null, ?MessageLimits $limits = null): MessageDocument
    {
        $effectiveLimits = $limits ?? $this->limits;
        $this->walk(document: $document, editing: true, stored: $stored, limits: $effectiveLimits);

        if (! $this->nodes instanceof NodeRegistry || $this->nodes->isEmpty()) {
            return $document;
        }
        // Only a document that passed the byte, node and depth bounds is walked again to upgrade it.
        [$upgraded, $failed, $nodes] = new NodeVersioning($this->nodes)->upgradeDocument($document);

        if ($failed !== []) {
            $this->reject(
                detail: "extension_payload_invalid:{$failed[0]}:upgrade_failed",
                message: "Extension [{$failed[0]}] could not be upgraded to its current version.",
            );
        }

        if ($upgraded !== $document) {
            $this->enforceByteBound(document: $upgraded, limits: $effectiveLimits);

            foreach ($nodes as $attrs) {
                $slug = Values::string($attrs['ext']);
                $this->nodeValidator->validatePayload(definition: $this->nodes->get($slug), slug: $slug, attrs: Values::record($attrs));
            }
        }

        return $upgraded;
    }

    /**
     * Reject a document whose serialized (JSON-encoded) size exceeds the
     * configured byte ceiling, BEFORE the deep walk runs — so a maliciously huge
     * body is turned away without paying the traversal cost (DoS guard).
     * Only the explicit unsafe switch disables the bound.
     */
    public function enforceByteBound(MessageDocument $document, ?MessageLimits $limits = null): void
    {
        $effectiveLimits = $limits ?? $this->limits;
        $max = $effectiveLimits->maxContentBytes;

        if ($effectiveLimits->unbounded) {
            return;
        }

        $encoded = json_encode($document->toArray());

        if ($encoded === false || strlen($encoded) > $max) {
            $this->reject(
                detail: 'content_too_large',
                message: "A chatom document may not exceed {$max} bytes when serialized.",
            );
        }
    }

    private function walk(MessageDocument $document, bool $editing, ?MessageDocument $stored, MessageLimits $limits): void
    {
        $state = DocumentWalkState::forWalk(editing: $editing, stored: $stored, limits: $limits);

        $this->enforceByteBound(document: $document, limits: $limits);

        if ($document->schemaVersion < 1 || $document->schemaVersion > MessageDocument::SCHEMA_VERSION) {
            $this->reject(
                detail: 'unsupported_schema_version',
                message: "Unsupported chatom document schemaVersion [{$document->schemaVersion}].",
            );
        }

        foreach ($document->content as $node) {
            $this->validateBlockNode(node: $node, depth: 1, state: $state);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateBlockNode(array $node, int $depth, DocumentWalkState $state): void
    {
        $this->countNode(state: $state);
        $this->enforceDepthBound(depth: $depth, state: $state);

        $type = $this->nodeType(node: $node);

        if (! in_array($type, self::BLOCK_NODES, strict: true)) {
            $this->reject(detail: "block_node_not_allowed:{$type}", message: "Block node [{$type}] is not allowed.");
        }

        if ($type === 'extension') {
            $this->nodeValidator->validate(node: $node, state: $state);

            return;
        }

        // paragraph — its content array holds inline nodes only.
        foreach ($this->childNodes(node: $node) as $child) {
            $this->validateInlineNode(node: $child, depth: $depth + 1, state: $state);
        }
    }

    /**
     * Validate an inline node and, crucially, RECURSE into any children so no
     * node carries unvalidated descendants. `link` is the only inline node that
     * may hold inline children; every leaf/atom node (text, mention, emoji, the
     * inline extension) is rejected if it carries a `content` array.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateInlineNode(array $node, int $depth, DocumentWalkState $state): void
    {
        $this->countNode(state: $state);
        $this->enforceDepthBound(depth: $depth, state: $state);

        $type = $this->nodeType(node: $node);

        if (! in_array($type, self::INLINE_NODES, strict: true)) {
            $this->reject(detail: "inline_node_not_allowed:{$type}", message: "Inline node [{$type}] is not allowed.");
        }

        match ($type) {
            'text' => $this->validateTextNode(node: $node),
            'mention' => $this->validateMentionNode(node: $node),
            'link' => $this->validateLinkNode(node: $node, depth: $depth, state: $state),
            'emoji' => $this->validateEmojiNode(node: $node),
            default => $this->nodeValidator->validate(node: $node, state: $state),
        };
    }

    /**
     * Reject any leaf/atom inline node (text, mention, emoji) that carries a
     * `content` array — these node kinds have no inline children, so an array
     * there is a smuggling vector for a forbidden/unknown nested node. Closing it
     * keeps validation total: no node may carry unvalidated children.
     *
     * @param  array<string, mixed>  $node
     */
    private function rejectInlineChildren(array $node, string $type): void
    {
        if (array_key_exists('content', $node)) {
            $this->reject(
                detail: "content_not_allowed:{$type}",
                message: "An inline [{$type}] node may not carry a content array.",
            );
        }
    }

    /**
     * Increment the node counter and reject once the configured ceiling is
     * crossed. Called on every node the walk reaches, so the bound is enforced
     * mid-traversal without a separate counting pass.
     */
    private function countNode(DocumentWalkState $state): void
    {
        $count = $state->incrementNodeCount();

        $max = $state->limits->maxNodes;

        if ($state->limits->exceedsNodes($count)) {
            $this->reject(
                detail: 'too_many_nodes',
                message: "A chatom document may contain at most {$max} nodes.",
            );
        }
    }

    /**
     * Reject once the walk descends past the configured nesting-depth ceiling.
     * Called on every node the walk reaches with its 1-based depth, so the bound
     * is enforced mid-traversal — mirroring the frontend cap so a deeply-nested
     * but byte-small doc can't pass the server yet break the client. The explicit
     * unsafe switch is the only way to disable this bound.
     */
    private function enforceDepthBound(int $depth, DocumentWalkState $state): void
    {
        $max = $state->limits->maxDepth;

        if ($state->limits->exceedsDepth($depth)) {
            $this->reject(
                detail: 'max_depth_exceeded',
                message: "A chatom document may not nest deeper than {$max} levels.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateTextNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'text');

        if (! is_string($node['text'] ?? null)) {
            $this->reject(detail: 'text_node_missing_text', message: 'A text node requires a string "text".');
        }

        $marks = $node['marks'] ?? [];

        if (! is_array($marks)) {
            $this->reject(detail: 'text_node_invalid_marks', message: 'A text node "marks" must be a list.');
        }

        foreach ($marks as $mark) {
            $markType = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (! is_string($markType) || ! in_array($markType, self::ALLOWED_MARKS, strict: true)) {
                $this->reject(
                    detail: 'text_node_mark_not_allowed',
                    message: 'A text node mark must be one of: bold, italic, code.',
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateMentionNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'mention');

        $attrs = $this->attrs(node: $node);

        if (! MentionTarget::names($attrs)) {
            $this->reject(
                detail: 'mention_missing_actor_id',
                message: 'A mention node requires attrs.actorType and attrs.actorId.',
            );
        }

        if (! MentionTarget::of($attrs) instanceof ActorRef) {
            $this->reject(
                detail: 'mention_invalid_target',
                message: 'A mention node needs an attrs.actorId of 1..64 bytes with a lowercase attrs.actorType.',
            );
        }
    }

    /**
     * A `link` is the one inline node that may hold inline children. After its own
     * href/protocol check it recurses into every child and validates it as an
     * inline node — so a `javascript:` link or an unknown node nested under a link
     * is rejected, not persisted verbatim.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateLinkNode(array $node, int $depth, DocumentWalkState $state): void
    {
        $href = $this->attrs(node: $node)['href'] ?? null;

        if (! is_string($href) || $href === '') {
            $this->reject(detail: 'link_missing_href', message: 'A link node requires attrs.href.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $href) === 1) {
            $this->reject(detail: 'link_invalid_href', message: 'A link node attrs.href may not contain control characters.');
        }

        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

        if (! in_array($scheme, self::ALLOWED_LINK_PROTOCOLS, strict: true)) {
            $this->reject(
                detail: "link_protocol_not_allowed:{$scheme}",
                message: "Link protocol [{$scheme}] is not allowed; use http, https or mailto.",
            );
        }

        if ($scheme === 'http' || $scheme === 'https') {
            $this->validateHttpHref($href);
        } else {
            $this->validateMailtoHref($href);
        }

        foreach ($this->childNodes(node: $node) as $child) {
            $this->validateInlineNode(node: $child, depth: $depth + 1, state: $state);
        }
    }

    private function validateHttpHref(string $href): void
    {
        if (preg_match('#^https?://\S#i', $href) !== 1) {
            $this->reject(detail: 'link_invalid_href', message: 'An http(s) link href must begin with http:// or https:// followed by a host.');
        }

        $host = parse_url($href, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            $this->reject(detail: 'link_invalid_href', message: 'An http(s) link href requires a non-empty host.');
        }

        $schemePos = strpos($href, '://');
        $afterScheme = $schemePos !== false ? substr($href, $schemePos + 3) : '';
        $authority = substr($afterScheme, 0, strcspn($afterScheme, '/?#'));

        if (str_contains($authority, '\\')) {
            $this->reject(detail: 'link_invalid_href', message: 'An http(s) link authority may not contain backslashes.');
        }
    }

    private function validateMailtoHref(string $href): void
    {
        if (preg_match('/^mailto:\S+$/i', $href) !== 1) {
            $this->reject(detail: 'link_invalid_href', message: 'A mailto link href must have a non-empty target with no whitespace.');
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateEmojiNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'emoji');

        $emoji = $this->attrs(node: $node)['emoji'] ?? null;
        $shortcode = $this->attrs(node: $node)['shortcode'] ?? null;

        if (! is_string($emoji) && ! is_string($shortcode)) {
            $this->reject(
                detail: 'emoji_missing_value',
                message: 'An emoji node requires attrs.emoji or attrs.shortcode.',
            );
        }
    }

    /**
     * The node's declared type, or '' when absent — surfaced as a rejection by
     * the allowlist check rather than silently skipped.
     *
     * @param  array<string, mixed>  $node
     */
    private function nodeType(array $node): string
    {
        $type = $node['type'] ?? null;

        return is_string($type) ? $type : '';
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function attrs(array $node): array
    {
        /** @var array<string, mixed> $attrs */
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        return $attrs;
    }

    /**
     * The node's child content, each entry coerced to an array node. A non-list
     * content is rejected.
     *
     * @param  array<string, mixed>  $node
     * @return array<int, array<string, mixed>>
     */
    private function childNodes(array $node): array
    {
        if (! array_key_exists('content', $node)) {
            return [];
        }

        if (! is_array($node['content'])) {
            $this->reject(detail: 'node_invalid_content', message: 'A node "content" must be a list of child nodes.');
        }

        /** @var array<int, array<string, mixed>> $children */
        $children = [];

        /** @var mixed $child */
        foreach ($node['content'] as $child) {
            if (! is_array($child)) {
                $this->reject(detail: 'node_invalid_child', message: 'Each child node must be an object.');
            }

            /** @var array<string, mixed> $child */
            $children[] = $child;
        }

        return $children;
    }

    private function reject(string $detail, string $message): never
    {
        throw new MessageRejectedException(reason: new ContentRejection($detail), message: $message);
    }
}
