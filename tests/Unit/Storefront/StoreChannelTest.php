<?php

declare(strict_types=1);

namespace Tests\Unit\Storefront;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Support\StoreChannel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StoreChannel::class)]
final class StoreChannelTest extends TestCase
{
    public function test_prefers_commerce_channel_attribute_and_falls_back_to_legacy_channel(): void
    {
        $binding = new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64));

        $attrScope = new SiteScope(
            'inst-1',
            'acc-1',
            null,
            'site-1',
            'ru',
            $binding,
            1,
            channel: ['id' => 'legacy'],
            attributes: ['commerce.channel' => ['id' => 'attr-channel']],
        );
        self::assertSame(['id' => 'attr-channel'], StoreChannel::fromScope($attrScope));

        $fallbackScope = new SiteScope(
            'inst-1',
            'acc-1',
            null,
            'site-1',
            'ru',
            $binding,
            1,
            channel: ['id' => 'legacy'],
            attributes: ['commerce.channel' => 'not-an-array'],
        );
        self::assertSame(['id' => 'legacy'], StoreChannel::fromScope($fallbackScope));

        $emptyScope = new SiteScope('inst-1', 'acc-1', null, 'site-1', 'ru', $binding, 1);
        self::assertNull(StoreChannel::fromScope($emptyScope));
    }
}
