<?php

declare(strict_types=1);

namespace Tests\Unit\Installer;

use FlexCMS\Delivery\Bootstrap\SecretScrubber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecretScrubber::class)]
final class SecretScrubberTest extends TestCase
{
    public function test_scrubs_registered_secrets_raw_url_encoded_and_base64(): void
    {
        $secret = 's3cr3t/key+value=1!';
        $scrubber = new SecretScrubber([$secret]);
        $scrubber->register(null);
        $scrubber->register('');
        $scrubber->register($secret); // duplicate registration is idempotent

        $input = sprintf(
            'raw=%s url=%s b64=%s',
            $secret,
            urlencode($secret),
            base64_encode($secret),
        );

        $scrubbed = $scrubber->scrub($input);

        self::assertStringNotContainsString($secret, $scrubbed);
        self::assertStringNotContainsString(urlencode($secret), $scrubbed);
        self::assertStringNotContainsString(base64_encode($secret), $scrubbed);
        self::assertSame('raw=[REDACTED] url=[REDACTED] b64=[REDACTED]', $scrubbed);
    }

    public function test_does_not_base64_scrub_secrets_shorter_than_six_bytes(): void
    {
        $short = 'abcde';
        $scrubber = new SecretScrubber([$short]);
        $b64 = base64_encode($short);

        $scrubbed = $scrubber->scrub("raw={$short} b64={$b64}");

        self::assertSame("raw=[REDACTED] b64={$b64}", $scrubbed);
    }

    public function test_scrubs_generic_header_and_dsn_patterns(): void
    {
        $scrubber = new SecretScrubber;

        $text = "Authorization: Bearer tok_12345\nX-Activation-Key: act_99999\ndsn=host=db;password=hunter2;sslmode=require";
        $scrubbed = $scrubber->scrub($text);

        self::assertStringNotContainsString('tok_12345', $scrubbed);
        self::assertStringNotContainsString('act_99999', $scrubbed);
        self::assertStringNotContainsString('hunter2', $scrubbed);
        self::assertStringContainsString('Authorization: Bearer [REDACTED]', $scrubbed);
        self::assertStringContainsString('X-Activation-Key: [REDACTED]', $scrubbed);
        self::assertStringContainsString('password=[REDACTED]', $scrubbed);
    }

    public function test_scrub_array_redacts_sensitive_keys_recursively_and_scrubs_values(): void
    {
        $scrubber = new SecretScrubber(['super-secret-value']);

        $result = $scrubber->scrubArray([
            'password' => 'plain',
            'db_Password_ro' => 'ro-pass',
            'apiSecret' => 'xyz',
            'activationKey' => 'act-1',
            'activation_key' => 'act-2',
            'privateKey' => 'pk',
            'appKey' => 'base64:abc',
            'authorization' => 'Bearer jwt',
            'count' => 42,
            'nested' => [
                'message' => 'leaked super-secret-value here',
                'safe' => 'hello',
                'secretToken' => 'hidden',
            ],
        ]);

        self::assertSame('[REDACTED]', $result['password']);
        self::assertSame('[REDACTED]', $result['db_Password_ro']);
        self::assertSame('[REDACTED]', $result['apiSecret']);
        self::assertSame('[REDACTED]', $result['activationKey']);
        self::assertSame('[REDACTED]', $result['activation_key']);
        self::assertSame('[REDACTED]', $result['privateKey']);
        self::assertSame('[REDACTED]', $result['appKey']);
        self::assertSame('[REDACTED]', $result['authorization']);
        self::assertSame(42, $result['count']);
        self::assertSame('leaked [REDACTED] here', $result['nested']['message']);
        self::assertSame('hello', $result['nested']['safe']);
        self::assertSame('[REDACTED]', $result['nested']['secretToken']);
    }
}
