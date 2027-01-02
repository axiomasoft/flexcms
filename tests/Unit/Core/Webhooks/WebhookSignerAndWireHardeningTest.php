<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Webhooks;

use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Internal\WebhookKeyRing;
use Flex\Webhooks\Laravel\WebhookBindingsRegistrar;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Packman\Config\Data\SecretRef;
use PHPUnit\Framework\TestCase;

final class WebhookSignerAndWireHardeningTest extends TestCase
{
    public function test_webhook_signer_is_scoped_and_refreshes_key_ring_after_forget_scoped_instances(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        $app->instance('config', new ConfigRepository([
            'flex-webhooks' => [
                'delivery_enabled' => true,
                'worker_ready' => true,
            ],
        ]));
        $counter = 0;
        $app->scoped(WebhookKeyRing::class, static function () use (&$counter): WebhookKeyRing {
            $counter++;
            $ring = new WebhookKeyRing;
            $ring->provision('primary', new SecretRef('whsec_'.base64_encode(str_repeat($counter === 1 ? 'A' : 'B', 32))), 0);

            return $ring;
        });

        (new WebhookBindingsRegistrar)->register($app);

        $signer1 = $app->make(WebhookSigner::class);
        $sig1 = $signer1->sign(deliveryId: 'msg-1', timestamp: 1_700_000_000, rawBody: '{"a":1}', secretRefs: ['primary']);

        $app->forgetScopedInstances();

        $signer2 = $app->make(WebhookSigner::class);
        $sig2 = $signer2->sign(deliveryId: 'msg-1', timestamp: 1_700_000_000, rawBody: '{"a":1}', secretRefs: ['primary']);

        self::assertNotSame($signer1, $signer2);
        self::assertNotSame($sig1->signatures, $sig2->signatures);
        self::assertSame(2, $counter);
    }
}
