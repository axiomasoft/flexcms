<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use Flex\Kernel\Encoding\Base64Url;
use PHPUnit\Framework\TestCase;

final class Base64UrlTest extends TestCase
{
    public function test_encode_and_decode_round_trip_without_padding(): void
    {
        foreach (['f', 'fo', 'foo', 'foob', 'fooba', 'foobar', "\x00\xff\xfb\xfc\xfd\xfe"] as $sample) {
            $encoded = Base64Url::encode($sample);
            self::assertStringNotContainsString('=', $encoded);
            self::assertStringNotContainsString('+', $encoded);
            self::assertStringNotContainsString('/', $encoded);
            self::assertSame($sample, Base64Url::decode($encoded));
            self::assertSame($sample, Base64Url::decodeStrict($encoded));
        }
        self::assertSame('', Base64Url::encode(''));
    }

    public function test_decode_accepts_padding_while_decode_strict_rejects_padding_and_non_canonical_bits(): void
    {
        self::assertNull(Base64Url::decode(''));
        self::assertNull(Base64Url::decodeStrict(''));
        self::assertNull(Base64Url::decode('a'));
        self::assertNull(Base64Url::decodeStrict('a'));
        self::assertNull(Base64Url::decode('bad+char'));
        self::assertNull(Base64Url::decodeStrict('bad+char'));

        // "foo" -> "Zm9v", "f" -> "Zg" (padded "Zg==")
        self::assertSame('f', Base64Url::decode('Zg=='));
        self::assertNull(Base64Url::decodeStrict('Zg=='));

        // Non-canonical trailing bits: "Zh" decodes to "f" (same as "Zg"), so decodeStrict must reject it.
        self::assertSame('f', Base64Url::decode('Zh'));
        self::assertNull(Base64Url::decodeStrict('Zh'));
        self::assertSame('f', Base64Url::decodeStrict('Zg'));
    }
}
