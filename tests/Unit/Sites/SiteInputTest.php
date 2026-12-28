<?php

declare(strict_types=1);

namespace Tests\Unit\Sites;

use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteKey;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SiteInput::class)]
final class SiteInputTest extends TestCase
{
    public function test_normalizes_case_and_idn_hostnames_and_rejects_invalid_hosts(): void
    {
        self::assertSame('shop.example.com', SiteInput::normalize('SHOP.Example.COM'));
        self::assertSame('xn--e1afmkfd.xn--p1ai', SiteInput::normalize('пример.рф'));

        foreach ([
            '',
            'example.com.',
            'example.com:443',
            'https://example.com',
            'bad host.com',
            'foo/bar',
            '-invalid.example',
        ] as $bad) {
            try {
                SiteInput::normalize($bad);
                self::fail("Expected Denied for invalid host '{$bad}'.");
            } catch (Denied $e) {
                self::assertSame('domain', $e->getMessage());
                self::assertSame(404, $e->getCode());
            }
        }
    }

    public function test_registered_factory_stores_site_key(): void
    {
        $key = new SiteKey('inst-1', 'site-1');
        $input = SiteInput::registered($key);

        self::assertNull($input->domain);
        self::assertSame($key, $input->key);
    }

    public function test_http_accepts_matching_https443_host_and_rejects_forwarded_or_mismatched_headers(): void
    {
        $valid = Request::create('https://shop.example.com/about', 'GET', server: [
            'HTTPS' => 'on',
            'SERVER_NAME' => 'shop.example.com',
            'SERVER_PORT' => '443',
            'HTTP_HOST' => 'shop.example.com:443',
        ]);
        self::assertSame('shop.example.com', SiteInput::http($valid)->domain);

        $insecure = Request::create('http://shop.example.com/', 'GET', server: [
            'SERVER_NAME' => 'shop.example.com',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'shop.example.com',
        ]);
        $forwarded = Request::create('https://shop.example.com/', 'GET', server: [
            'HTTPS' => 'on',
            'SERVER_NAME' => 'shop.example.com',
            'SERVER_PORT' => '443',
            'HTTP_HOST' => 'shop.example.com',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);
        $mismatch = Request::create('https://shop.example.com/', 'GET', server: [
            'HTTPS' => 'on',
            'SERVER_NAME' => 'shop.example.com',
            'SERVER_PORT' => '443',
        ]);
        $mismatch->headers->set('host', 'other.example.com');

        foreach ([$insecure, $forwarded, $mismatch] as $req) {
            try {
                SiteInput::http($req);
                self::fail('Expected Denied for invalid HTTP SiteInput.');
            } catch (Denied $e) {
                self::assertSame('domain', $e->getMessage());
                self::assertSame(404, $e->getCode());
            }
        }
    }
}
