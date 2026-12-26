<?php

declare(strict_types=1);

namespace Tests\Unit\Sites;

use FlexCMS\Sites\Capabilities\SiteCapabilities;
use FlexCMS\Sites\Denied;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SiteCapabilities::class)]
final class SiteCapabilitiesTest extends TestCase
{
    public function test_enables_disables_lists_and_isolates_capabilities(): void
    {
        $a = new SiteCapabilities;
        $b = new SiteCapabilities;

        $a->enable('forms');
        $a->enable(' commerce ');
        $a->enable('forms');
        $a->enable('   ');

        self::assertTrue($a->has('forms'));
        self::assertTrue($a->has('commerce'));
        self::assertFalse($a->has('chat'));
        self::assertFalse($b->has('forms'));
        self::assertSame(['commerce', 'forms'], $a->all());
        self::assertSame([], $b->all());

        $a->require('forms');
        $a->disable(' commerce ');
        self::assertFalse($a->has('commerce'));
        self::assertSame(['forms'], $a->all());
    }

    public function test_require_throws_denied_when_capability_missing(): void
    {
        $caps = new SiteCapabilities;

        try {
            $caps->require('chat');
            self::fail('Expected Denied for missing capability.');
        } catch (Denied $e) {
            self::assertSame('capability_unavailable:chat', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }
    }
}
