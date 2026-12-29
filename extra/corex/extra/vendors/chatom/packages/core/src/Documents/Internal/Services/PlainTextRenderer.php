<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Packman\Attributes\Internal;

/**
 * Derives the plaintext projection of a chatom document — the value stored in
 * the message `body` column and used by the search driver, push previews,
 * mention extraction and as the message-level fallback text (never index or
 * notify on markup; derive plaintext from the doc tree).
 *
 * Walking rules:
 *   - `text` nodes contribute their text verbatim;
 *   - `mention` nodes render their display label (attrs.label ?? @actorId);
 *   - `emoji` nodes render their unicode emoji (or :shortcode:);
 *   - `link` nodes render their inline text content;
 *   - `extension` nodes render their attrs.fallbackText;
 *   - blocks are joined with a blank line ("\n\n").
 *
 * Stateless and dependency-free — the ValidateContent pipe constructs it
 * directly.
 */
#[Internal]
final class PlainTextRenderer
{
    public function render(MessageDocument $document): string
    {
        $blocks = [];

        foreach ($document->content as $node) {
            $blocks[] = $this->renderBlock(node: $node);
        }

        return trim(implode("\n\n", array_filter($blocks, static fn (string $block): bool => $block !== '')));
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function renderBlock(array $node): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';

        if ($type === 'extension') {
            return $this->fallbackText(node: $node);
        }

        return $this->renderInline(nodes: $this->childNodes(node: $node));
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     */
    private function renderInline(array $nodes): string
    {
        $out = '';

        foreach ($nodes as $node) {
            $out .= $this->renderInlineNode(node: $node);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function renderInlineNode(array $node): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';

        return match ($type) {
            'text' => is_string($node['text'] ?? null) ? $node['text'] : '',
            'mention' => $this->mentionLabel(node: $node),
            'emoji' => $this->emojiText(node: $node),
            'link' => $this->renderInline(nodes: $this->childNodes(node: $node)),
            'extension' => $this->fallbackText(node: $node),
            default => $this->renderInline(nodes: $this->childNodes(node: $node)),
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function mentionLabel(array $node): string
    {
        $attrs = $this->attrs(node: $node);

        $label = $attrs['label'] ?? null;

        if (is_string($label) && $label !== '') {
            return $label;
        }

        $target = MentionTarget::of($attrs);

        return '@'.($target instanceof ActorRef ? $target->id : '');
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function emojiText(array $node): string
    {
        $attrs = $this->attrs(node: $node);

        $emoji = $attrs['emoji'] ?? null;

        if (is_string($emoji) && $emoji !== '') {
            return $emoji;
        }

        $shortcode = $attrs['shortcode'] ?? null;

        return is_string($shortcode) && $shortcode !== '' ? ":{$shortcode}:" : '';
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function fallbackText(array $node): string
    {
        $fallback = $this->attrs(node: $node)['fallbackText'] ?? null;

        return is_string($fallback) ? $fallback : '';
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<int, array<string, mixed>>
     */
    private function childNodes(array $node): array
    {
        if (! is_array($node['content'] ?? null)) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $children */
        $children = [];

        /** @var mixed $child */
        foreach ($node['content'] as $child) {
            if (is_array($child)) {
                /** @var array<string, mixed> $child */
                $children[] = $child;
            }
        }

        return $children;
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
}
