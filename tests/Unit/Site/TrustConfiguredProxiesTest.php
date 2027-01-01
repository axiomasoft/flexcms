<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use Flex\Site\Http\TrustConfiguredProxies;
use Flex\Site\Http\TrustProxiesConfig;
use Illuminate\Http\Request;
use Packman\Config\Exceptions\InvalidConfiguration;
use PHPUnit\Framework\TestCase;

final class TrustConfiguredProxiesTest extends TestCase
{
    public function test_header_mask_applies_only_to_a_trusted_peer(): void
    {
        $options = TrustProxiesConfig::fromArray([
            'proxies' => '192.0.2.0/24, 2001:db8::/32',
            'headers' => Request::HEADER_X_FORWARDED_FOR,
        ]);
        $middleware = new TrustConfiguredProxies($options);
        self::assertSame(['192.0.2.0/24', '2001:db8::/32'], $options->proxies);
        $previous = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        if ($headers < 0 || $headers > 63) {
            self::fail('Unexpected trusted proxy mask before test.');
        }
        try {
            foreach (['192.0.2.12' => '198.51.100.1', '203.0.113.1' => '203.0.113.1'] as $peer => $expected) {
                $request = Request::create('https://site.test/', server: [
                    'REMOTE_ADDR' => $peer,
                    'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
                    'HTTP_X_FORWARDED_HOST' => 'other.test',
                ]);
                $middleware->handle($request, static function (Request $request) use ($expected): void {
                    self::assertSame($expected, $request->ip());
                    self::assertSame('site.test', $request->getHost());
                });
            }
        } finally {
            Request::setTrustedProxies($previous, $headers);
        }
    }

    public function test_invalid_network_does_not_fall_back_to_trusting_all_peers(): void
    {
        $this->expectException(InvalidConfiguration::class);
        TrustProxiesConfig::fromArray(['proxies' => '192.0.2.0/40']);
    }
}
