<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Services;

use Chatom\Documents\Data\MessageDocument;
use Packman\Attributes\Internal;

/**
 * Read-only counter of the moderation-relevant node kinds in a chatom document — the
 * links, images and mentions a post carries. It is the parse behind ContentLimitsPipe:
 * a single recursive walk of the (already-validated on write) node tree, so the pipe
 * compares plain integers against the configured caps and never re-implements the walk.
 *
 * It persists nothing and holds no state. Mentions are counted from the document's own
 * mention nodes (reusing MessageDocument::mentions so a mention is counted the same
 * way the durable Mention rows are resolved), so the count matches what the client
 * actually embedded, not a loose plaintext regex.
 */
#[Internal]
final readonly class ForumDocumentInventory
{
    /**
     * The number of DISTINCT mention targets in the document — the same set
     * ParseMentions resolves to durable Mention rows.
     */
    public function mentionCount(MessageDocument $document): int
    {
        return count($document->mentions());
    }

    /**
     * The number of link occurrences in the document: every `link` mark on a text node
     * plus any dedicated link node. Counted per occurrence (two links to the same URL
     * count twice) — a flooded post is what the cap guards against.
     */
    public function linkCount(MessageDocument $document): int
    {
        return $this->count($document, fn (array $node): int => $this->linksIn($node));
    }

    /**
     * The number of image nodes in the document. Reserved / harmless in v1: image nodes
     * are not in the DocumentValidator allowlist, so they are never renderable or allowed
     * and no cap consumes this count.
     */
    public function imageCount(MessageDocument $document): int
    {
        return $this->count($document, fn (array $node): int => ($node['type'] ?? null) === 'image' ? 1 : 0);
    }

    /**
     * Walk the node tree, summing the per-node contribution the callback returns.
     *
     * @param  callable(array<string, mixed>): int  $contribution
     */
    private function count(MessageDocument $document, callable $contribution): int
    {
        return $this->walk(nodes: $document->content, contribution: $contribution);
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  callable(array<string, mixed>): int  $contribution
     */
    private function walk(array $nodes, callable $contribution): int
    {
        $total = 0;

        foreach ($nodes as $node) {
            $total += $contribution($node);

            if (is_array($node['content'] ?? null)) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $node['content'];
                $total += $this->walk(nodes: $children, contribution: $contribution);
            }
        }

        return $total;
    }

    /**
     * The link occurrences on a single node: a `link` mark on a text node counts, and a
     * dedicated link-typed node counts once.
     *
     * @param  array<string, mixed>  $node
     */
    private function linksIn(array $node): int
    {
        $count = 0;

        if (($node['type'] ?? null) === 'link') {
            $count++;
        }

        if (is_array($node['marks'] ?? null)) {
            foreach ($node['marks'] as $mark) {
                if (is_array($mark) && ($mark['type'] ?? null) === 'link') {
                    $count++;
                }
            }
        }

        return $count;
    }
}
