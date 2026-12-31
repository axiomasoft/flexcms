<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use Flex\Render\Formatting\SafeRichTextRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SafeRichTextRenderer::class)]
final class SafeRichTextRendererTest extends TestCase
{
    public function test_parses_headings_paragraphs_lists_quotes_and_inlines(): void
    {
        $md = <<<'MD'
# Title

Hello **world** and *friends* with `code` and [docs](https://example.test/docs).

- First
- Second

1. One
2. Two

> Quoted line
MD;

        $html = SafeRichTextRenderer::toSafeHtml($md);

        self::assertStringContainsString('<h1>Title</h1>', $html);
        self::assertStringContainsString('<strong>world</strong>', $html);
        self::assertStringContainsString('<em>friends</em>', $html);
        self::assertStringContainsString('<code>code</code>', $html);
        self::assertStringContainsString('<a href="https://example.test/docs" rel="noopener noreferrer">docs</a>', $html);
        self::assertStringContainsString('<ul><li>First</li><li>Second</li></ul>', $html);
        self::assertStringContainsString('<ol><li>One</li><li>Two</li></ol>', $html);
        self::assertStringContainsString('<blockquote>Quoted line</blockquote>', $html);
    }

    public function test_neutralizes_xss_and_unsafe_urls(): void
    {
        $md = '<script>alert(1)</script> [click](javascript:alert(2)) [img](data:text/html,<script>) [ok](/about)';
        $html = SafeRichTextRenderer::toSafeHtml($md);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('data:text/html', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('<a href="/about" rel="noopener noreferrer">ok</a>', $html);
        self::assertFalse(SafeRichTextRenderer::isSafeUrl('//evil.test/x'));
        self::assertFalse(SafeRichTextRenderer::isSafeUrl("java\nscript:alert(1)"));
        self::assertTrue(SafeRichTextRenderer::isSafeUrl('mailto:info@example.test'));
    }

    public function test_hostile_unclosed_link_does_not_trigger_catastrophic_backtracking(): void
    {
        $hostile = '[a]('.str_repeat('(a)', 5000);
        $start = hrtime(true);
        $html = SafeRichTextRenderer::toSafeHtml($hostile);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000.0;

        self::assertLessThan(200.0, $elapsedMs);
        self::assertStringContainsString('[a](', $html);
        self::assertStringNotContainsString('<a ', $html);
    }
}
