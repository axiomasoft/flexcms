<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Internal;

/**
 * Deterministic, zero-dependency HTML-to-Markdown converter used by CMS importers
 * so imported `core.rich-text` blocks satisfy `ValidateDocument` strictly (`markdown` field).
 */
final class HtmlToMarkdown
{
    public const int MAX_LENGTH = 20000;

    public static function convert(string $html, string $fallback = ''): string
    {
        $source = trim($html);
        if ($source === '') {
            return trim($fallback) !== '' ? mb_substr(trim($fallback), 0, self::MAX_LENGTH) : '';
        }

        // Remove active content blocks completely before tag conversion.
        $text = (string) preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1>#is', '', $source);

        // Convert common semantic HTML structures to clean Markdown.
        $text = (string) preg_replace_callback(
            '#<h([1-6])\b[^>]*>(.*?)</h\1>#is',
            static fn (array $m): string => "\n\n".str_repeat('#', max(1, min(6, (int) $m[1]))).' '.trim(strip_tags($m[2]))."\n\n",
            $text,
        );
        $text = (string) preg_replace_callback(
            '#<a\b[^>]*href=["\'](https?://[^"\']+|/[^"\']*)["\'][^>]*>(.*?)</a>#is',
            static function (array $m): string {
                $label = trim(strip_tags($m[2]));
                $href = trim($m[1]);

                return $label !== '' ? "[{$label}]({$href})" : $href;
            },
            $text,
        );
        $text = (string) preg_replace('#<(strong|b)\b[^>]*>(.*?)</\1>#is', '**$2**', $text);
        $text = (string) preg_replace('#<(em|i)\b[^>]*>(.*?)</\1>#is', '*$2*', $text);
        $text = (string) preg_replace('#<li\b[^>]*>(.*?)</li>#is', "\n- $1", $text);
        $text = (string) preg_replace('#<br\s*/?>#i', "\n", $text);
        $text = (string) preg_replace('#</(p|div|section|article|blockquote|ul|ol)>#i', "\n\n", $text);

        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        $text = trim($text);

        if ($text === '' && trim($fallback) !== '') {
            $text = trim($fallback);
        }

        return mb_substr($text, 0, self::MAX_LENGTH);
    }
}
