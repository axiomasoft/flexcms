<?php

declare(strict_types=1);

namespace FlexCMS\Render\Formatting;

/**
 * Zero-XSS safe Markdown subset parser producing structured AST nodes so public
 * Blade block templates render rich text strictly with escaped `{{ ... }}` output
 * (no raw `{!! ... !!}` needed, fully compatible with TemplateGuard).
 *
 * Supported block syntax: headings (#..######), paragraphs, unordered lists (-/*),
 * ordered lists (1.), blockquotes (>).
 * Supported inline syntax: **bold**, *italic*, `code`, [label](safe-url).
 * Rejects/neutralizes raw HTML, javascript:/vbscript:/data: URLs, and script tags.
 */
final class SafeRichTextRenderer
{
    /**
     * Parses Markdown text into safe structured block AST entries.
     *
     * @return list<array{type: string, level?: int, inlines?: list<array{type: string, text: string, href?: string}>, items?: list<list<array{type: string, text: string, href?: string}>>}>
     */
    public static function parse(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $normalized = str_replace("\0", '', $normalized);
        $lines = explode("\n", $normalized);
        $blocks = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;

                continue;
            }

            // Headings: # .. ######
            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m) === 1) {
                $blocks[] = [
                    'type' => 'heading',
                    'level' => strlen($m[1]),
                    'inlines' => self::parseInline(trim($m[2])),
                ];
                $i++;

                continue;
            }

            // Blockquote: > ...
            if (str_starts_with($trimmed, '>')) {
                $quoteLines = [];
                while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                    $quoteLines[] = ltrim(substr(trim($lines[$i]), 1));
                    $i++;
                }
                $blocks[] = [
                    'type' => 'blockquote',
                    'inlines' => self::parseInline(implode(' ', $quoteLines)),
                ];

                continue;
            }

            // Unordered list: - or *
            if (preg_match('/^[-*]\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^[-*]\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = self::parseInline(trim($m[1]));
                    $i++;
                }
                $blocks[] = [
                    'type' => 'ul',
                    'items' => $items,
                ];

                continue;
            }

            // Ordered list: 1. ...
            if (preg_match('/^\d+\.\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^\d+\.\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = self::parseInline(trim($m[1]));
                    $i++;
                }
                $blocks[] = [
                    'type' => 'ol',
                    'items' => $items,
                ];

                continue;
            }

            // Paragraph: collect contiguous plain lines
            $paraLines = [];
            while ($i < $count) {
                $current = trim($lines[$i]);
                if (
                    $current === ''
                    || preg_match('/^(#{1,6}\s+|>\s*|[-*]\s+|\d+\.\s+)/', $current) === 1
                ) {
                    break;
                }
                $paraLines[] = $current;
                $i++;
            }

            $blocks[] = [
                'type' => 'paragraph',
                'inlines' => self::parseInline(implode(' ', $paraLines)),
            ];
        }

        return $blocks;
    }

    /**
     * Renders safe HTML directly from the AST (strictly escaped).
     * Useful for headless API consumers or unit verification.
     */
    public static function toSafeHtml(string $markdown): string
    {
        $html = [];
        foreach (self::parse($markdown) as $block) {
            $html[] = match ($block['type']) {
                'heading' => '<h'.($block['level'] ?? 2).'>'.self::renderInlines($block['inlines'] ?? []).'</h'.($block['level'] ?? 2).'>',
                'blockquote' => '<blockquote>'.self::renderInlines($block['inlines'] ?? []).'</blockquote>',
                'ul' => '<ul>'.implode('', array_map(static fn (array $items): string => '<li>'.self::renderInlines($items).'</li>', $block['items'] ?? [])).'</ul>',
                'ol' => '<ol>'.implode('', array_map(static fn (array $items): string => '<li>'.self::renderInlines($items).'</li>', $block['items'] ?? [])).'</ol>',
                default => '<p>'.self::renderInlines($block['inlines'] ?? []).'</p>',
            };
        }

        return implode("\n", $html);
    }

    /**
     * @param  list<array{type: string, text: string, href?: string}>  $inlines
     */
    private static function renderInlines(array $inlines): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '';
        foreach ($inlines as $node) {
            $text = $e($node['text']);
            $out .= match ($node['type']) {
                'strong' => '<strong>'.$text.'</strong>',
                'em' => '<em>'.$text.'</em>',
                'code' => '<code>'.$text.'</code>',
                'link' => isset($node['href']) && self::isSafeUrl($node['href'])
                    ? '<a href="'.$e($node['href']).'" rel="noopener noreferrer">'.$text.'</a>'
                    : $text,
                default => $text,
            };
        }

        return $out;
    }

    /**
     * Validates that a link URL uses only safe schemes (`http:`, `https:`, `mailto:`, relative `/`, `#`, `?`).
     */
    public static function isSafeUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return false;
        }
        // Reject ASCII control characters that browsers strip when parsing schemes.
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }
        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return true;
        }
        if (str_starts_with($trimmed, '#') || str_starts_with($trimmed, '?')) {
            return true;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https', 'mailto'], true);
    }

    /**
     * @return list<array{type: string, text: string, href?: string}>
     */
    private static function parseInline(string $text): array
    {
        $pattern = '/(\[([^\[\]]+)\]\(([^\s()]*(?:\([^()\s]*\)[^\s()]*)*)\)|\*\*([^*]+)\*\*|\*([^*]+)\*|`([^`]+)`)/u';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [['type' => 'text', 'text' => $text]];
        }

        // Re-scan with preg_match_all for exact token boundaries.
        $nodes = [];
        $offset = 0;
        $len = strlen($text);

        while ($offset < $len) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                $tail = substr($text, $offset);
                if ($tail !== '') {
                    $nodes[] = ['type' => 'text', 'text' => $tail];
                }
                break;
            }

            $matchPos = $m[0][1];
            if ($matchPos > $offset) {
                $nodes[] = ['type' => 'text', 'text' => substr($text, $offset, $matchPos - $offset)];
            }

            $full = $m[0][0];
            if (str_starts_with($full, '[') && isset($m[2][0], $m[3][0])) {
                $href = $m[3][0];
                if (self::isSafeUrl($href)) {
                    $nodes[] = ['type' => 'link', 'text' => $m[2][0], 'href' => $href];
                } else {
                    $nodes[] = ['type' => 'text', 'text' => $m[2][0]];
                }
            } elseif (str_starts_with($full, '**') && isset($m[4][0])) {
                $nodes[] = ['type' => 'strong', 'text' => $m[4][0]];
            } elseif (str_starts_with($full, '*') && isset($m[5][0])) {
                $nodes[] = ['type' => 'em', 'text' => $m[5][0]];
            } elseif (str_starts_with($full, '`') && isset($m[6][0])) {
                $nodes[] = ['type' => 'code', 'text' => $m[6][0]];
            } else {
                $nodes[] = ['type' => 'text', 'text' => $full];
            }

            $offset = $matchPos + strlen($full);
        }

        return $nodes === [] ? [['type' => 'text', 'text' => $text]] : $nodes;
    }
}
