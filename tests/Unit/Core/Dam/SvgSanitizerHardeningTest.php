<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Dam;

use Flex\Dam\Security\SvgSanitizer;
use PHPUnit\Framework\TestCase;

final class SvgSanitizerHardeningTest extends TestCase
{
    public function test_strips_smil_and_handler_elements_and_unsafe_style_urls_while_keeping_fragment_refs(): void
    {
        $sanitizer = new SvgSanitizer;
        $raw = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
                <defs>
                    <linearGradient id="grad1"><stop offset="0%" stop-color="#000"/></linearGradient>
                </defs>
                <animate attributeName="href" to="javascript:alert(1)" />
                <set attributeName="onmouseover" to="alert(2)" />
                <handler type="application/ecmascript">alert(3)</handler>
                <rect id="evil-url" width="10" height="10" style="fill:url(https://evil.test/track.svg)" />
                <rect id="evil-expr" width="10" height="10" style="background:expression(alert(1))" />
                <rect id="safe-grad" width="10" height="10" style="fill:url(#grad1)" />
            </svg>
            SVG;

        $clean = $sanitizer->sanitize($raw, hasUploadSvgPermission: true);

        self::assertStringNotContainsString('<animate', $clean);
        self::assertStringNotContainsString('<set', $clean);
        self::assertStringNotContainsString('<handler', $clean);
        self::assertStringNotContainsString('evil.test', $clean);
        self::assertStringNotContainsString('expression(', $clean);
        self::assertStringContainsString('url(#grad1)', $clean);
    }
}
