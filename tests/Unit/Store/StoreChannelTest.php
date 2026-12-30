<?php

declare(strict_types=1);

namespace Tests\Unit\Store;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexStore\Core\Support\StoreChannel;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

#[CoversClass(StoreChannel::class)]
final class StoreChannelTest extends TestCase
{
    public function test_resolves_channel_from_execution_context_and_config(): void
    {
        $app = new Application(dirname(__DIR__, 3));
        Container::setInstance($app);
        $app->singleton('config', static fn (): Repository => new Repository([
            'store' => [
                'channel' => 'retail',
                'channels' => [
                    'site-attr' => ['storeId' => 'site-attr', 'sellerId' => 'acc-1', 'channel' => 'custom'],
                ],
            ],
        ]));

        try {
            $attrCtx = new ExecutionContext(
                installationId: 'inst-1',
                tenantId: 'acc-1',
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension('acc-1', 'site', 'site-attr'),
                locale: 'ru',
                channel: 'retail',
                restoreEpoch: str_repeat('a', 64),
                appId: '01950000-0000-7000-8000-000000000002',
            );
            self::assertSame(
                ['storeId' => 'site-attr', 'sellerId' => 'acc-1', 'channel' => 'custom'],
                StoreChannel::fromContext($attrCtx),
            );

            $defaultCtx = new ExecutionContext(
                installationId: 'inst-1',
                tenantId: 'acc-1',
                isolationMode: IsolationMode::Single,
                scope: new ScopeDimension('acc-1', 'site', 'site-default'),
                locale: 'ru',
                channel: 'retail',
                restoreEpoch: str_repeat('a', 64),
                appId: '01950000-0000-7000-8000-000000000002',
            );
            self::assertSame(
                ['storeId' => 'site-default', 'sellerId' => 'acc-1', 'channel' => 'retail'],
                StoreChannel::fromContext($defaultCtx),
            );

            $app->instance('store.channel.attributes', ['id' => 'bound-channel']);
            self::assertSame(['id' => 'bound-channel'], StoreChannel::fromContext($defaultCtx));
        } finally {
            Container::setInstance(null);
        }
    }
}
