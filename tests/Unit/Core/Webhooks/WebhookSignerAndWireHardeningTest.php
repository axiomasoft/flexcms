<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Webhooks;

use Flex\Runtime\FileSecrets;
use Flex\Runtime\Wire\MountedWireKeys;
use Flex\Webhooks\Contracts\WebhookSigner;
use Flex\Webhooks\Data\WebhookOptions;
use Flex\Webhooks\Internal\WebhookKeyRing;
use Flex\Webhooks\Laravel\WebhookBindingsRegistrar;
use Flex\Wire\Client\CurlWireTransport;
use Flex\Wire\Client\WireTransportException;
use Flex\Wire\Signing\WireKey;
use Flex\Wire\WireRequest;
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
            'corex-webhooks' => [
                'delivery_enabled' => true,
                'worker_ready' => true,
            ],
        ]));
        $app->singleton(WebhookOptions::class, static fn (): WebhookOptions => new WebhookOptions(
            deliveryEnabled: true,
            workerReady: true,
            leaseSeconds: 30,
            bodyRetentionSeconds: 604_800,
            historyRetentionSeconds: 2_592_000,
            replayHorizonSeconds: 604_800,
            organizationDeniedCidrs: [],
            topics: [],
            projectors: [],
            maxAttempts: 5,
            retryHorizonSeconds: 86_400,
        ));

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

    public function test_curl_wire_transport_enforces_default_4mib_response_cap(): void
    {
        $oversized = str_repeat('x', CurlWireTransport::DEFAULT_MAX_RESPONSE_BYTES + 1);
        $transport = new CurlWireTransport(
            origins: ['peer-a' => 'https://peer-a.internal'],
            execute: static fn (\CurlHandle $curl): string => $oversized,
        );

        $this->expectException(WireTransportException::class);
        $transport->send(new WireRequest('POST', '/wire/v1/op', [], '{}'), 'peer-a', 5_000);
    }

    public function test_mounted_wire_keys_verifies_kids_with_dots_and_colons(): void
    {
        $dir = sys_get_temp_dir().'/flexcms-wire-kid-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        try {
            $rawKey = str_repeat('k', 32);
            $kid = 'cell.prod:2026-12';
            file_put_contents($dir.'/cell-a.json', json_encode([
                'active' => $kid,
                'keys' => [
                    $kid => base64_encode($rawKey),
                ],
            ], JSON_THROW_ON_ERROR));

            $keys = new MountedWireKeys(new FileSecrets($dir));
            $signing = $keys->signingKey('cell-a');
            $verifying = $keys->verificationKey('cell-a', $kid);

            self::assertSame($kid, $signing->id);
            self::assertInstanceOf(WireKey::class, $verifying);
            self::assertSame($signing->mac('probe'), $verifying->mac('probe'));
        } finally {
            @unlink($dir.'/cell-a.json');
            @rmdir($dir);
        }
    }
}
