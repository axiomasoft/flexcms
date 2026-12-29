<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use FlexCMS\Site\Exceptions\InvalidHostException;
use FlexCMS\Site\Http\HostNormalizer;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class HostNormalizerTest extends TestCase
{
    public function test_normalizes_case_port_and_paths(): void
    {
        self::assertSame('example.com', HostNormalizer::normalizeHost('EXAMPLE.COM:443'));
        self::assertSame('shop.example.org', HostNormalizer::normalizeHost('shop.example.org:8443'));
        self::assertSame('/en', HostNormalizer::normalizePath('/en/'));
        self::assertSame('/en/docs', HostNormalizer::normalizePath('//en//docs/'));
        self::assertSame('/', HostNormalizer::normalizePath(''));
    }

    public function test_rejects_duplicate_host_headers_and_malformed_hosts(): void
    {
        $req = Request::create('https://example.com/');
        $req->headers->set('Host', ['example.com', 'evil.example'], true);

        try {
            HostNormalizer::extractAndNormalizeHost($req);
            self::fail('Duplicate Host header must be rejected.');
        } catch (InvalidHostException $e) {
            self::assertSame(400, $e->getCode());
        }

        foreach (['', 'bad..example.com', 'evil.example/path', 'user@evil.example', 'example.com.'] as $bad) {
            try {
                HostNormalizer::normalizeHost($bad);
                self::fail("Malformed host '{$bad}' must be rejected.");
            } catch (InvalidHostException $e) {
                self::assertSame(400, $e->getCode());
            }
        }
    }
}
