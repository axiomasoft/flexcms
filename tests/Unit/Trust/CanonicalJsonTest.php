<?php

declare(strict_types=1);

namespace Tests\Unit\Trust;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(CanonicalJson::class)]
final class CanonicalJsonTest extends TestCase
{
    public function test_encode_sorts_keys_recursively_and_preserves_list_order(): void
    {
        $input = [
            'z' => 1,
            'a' => [
                'b' => 'hello/world',
                'a' => 'Привет',
                'list' => [3, 1, 2],
            ],
            'emptyObj' => new stdClass,
            'emptyList' => [],
        ];

        $encoded = CanonicalJson::encode($input);

        self::assertSame(
            '{"a":{"a":"Привет","b":"hello/world","list":[3,1,2]},"emptyList":[],"emptyObj":{},"z":1}',
            $encoded,
        );
        self::assertSame(hash('sha256', $encoded), CanonicalJson::digest($input));
    }

    public function test_encode_uses_ascii_byte_order_for_keys(): void
    {
        $encoded = CanonicalJson::encode(['a' => 1, 'B' => 2, '1' => 3, '_' => 4]);

        self::assertSame('{"1":3,"B":2,"_":4,"a":1}', $encoded);
    }

    public function test_encode_rejects_top_level_and_nested_floats(): void
    {
        $this->assertThrowsCode('canonical_float_not_allowed', static fn (): string => CanonicalJson::encode(1.5));
        $this->assertThrowsCode('canonical_float_not_allowed', static fn (): string => CanonicalJson::encode(['nested' => ['x' => 0.1]]));

        $obj = new stdClass;
        $obj->ratio = 2.5;
        $this->assertThrowsCode('canonical_float_not_allowed', static fn (): string => CanonicalJson::encode($obj));
    }

    public function test_decode_strict_with_shape_distinguishes_empty_object_and_array(): void
    {
        $result = CanonicalJson::decodeStrictWithShape('{"obj":{},"arr":[],"nested":{"a/b~c":{}}}');

        self::assertTrue(CanonicalJson::isJsonObject($result['value'], $result['types'], ''));
        self::assertTrue(CanonicalJson::isJsonObject($result['value']['obj'], $result['types'], '/obj'));
        self::assertFalse(CanonicalJson::isJsonList($result['value']['obj'], $result['types'], '/obj'));
        self::assertTrue(CanonicalJson::isJsonList($result['value']['arr'], $result['types'], '/arr'));
        self::assertFalse(CanonicalJson::isJsonObject($result['value']['arr'], $result['types'], '/arr'));
        self::assertSame('a~1b~0c', CanonicalJson::pointerSegment('a/b~c'));
        self::assertTrue(
            CanonicalJson::isJsonObject(
                $result['value']['nested']['a/b~c'],
                $result['types'],
                '/nested/'.CanonicalJson::pointerSegment('a/b~c'),
            ),
        );
    }

    public function test_decode_strict_handles_valid_unicode_surrogate_pair_and_escapes(): void
    {
        $decoded = CanonicalJson::decodeStrict('{"s":"\\uD83D\\uDE00\\n\\t\\/\\\\\\"\\b\\f\\r"}');

        self::assertSame(['s' => "😀\n\t/\\\"\x08\x0C\r"], $decoded);
    }

    public function test_decode_strict_rejects_malformed_and_adversarial_inputs(): void
    {
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict(''));
        $this->assertThrowsCode('payload_too_large', static fn (): mixed => CanonicalJson::decodeStrict('{"a":"12345"}', maxBytes: 8));
        $this->assertThrowsCode('invalid_utf8_bom', static fn (): mixed => CanonicalJson::decodeStrict("\xEF\xBB\xBF{}"));
        $this->assertThrowsCode('invalid_utf8', static fn (): mixed => CanonicalJson::decodeStrict("{\"a\":\"\xFF\"}"));
        $this->assertThrowsCode('trailing_json_bytes', static fn (): mixed => CanonicalJson::decodeStrict('{} {}'));
        $this->assertThrowsCode('duplicate_json_key', static fn (): mixed => CanonicalJson::decodeStrict('{"a":1,"a":2}'));
        $this->assertThrowsCode('duplicate_json_key', static fn (): mixed => CanonicalJson::decodeStrict('{"outer":{"k":1,"k":2}}'));
        $this->assertThrowsCode('json_depth_exceeded', static fn (): mixed => CanonicalJson::decodeStrict('[[[]]]', maxDepth: 2));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict('{"n":01}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict("{\"s\":\"a\x01b\"}"));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict('{"s":"\\uD800"}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict('{"s":"\\uDC00"}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => CanonicalJson::decodeStrict('{"s":"\\x20"}'));
        $this->assertThrowsCode('number_out_of_range', static fn (): mixed => CanonicalJson::decodeStrict('9999999999999999999999999999'));
    }

    public function test_decode_base64_strict_rejects_non_canonical_and_invalid_inputs(): void
    {
        self::assertSame('hello!', CanonicalJson::decodeBase64Strict(base64_encode('hello!'), 'sig'));

        $this->assertThrowsCode('invalid_base64', static fn (): string => CanonicalJson::decodeBase64Strict('', 'sig'));
        $this->assertThrowsCode('invalid_base64', static fn (): string => CanonicalJson::decodeBase64Strict('YWJjZA', 'sig'));
        $this->assertThrowsCode('invalid_base64', static fn (): string => CanonicalJson::decodeBase64Strict("YWJj\n", 'sig'));
        $this->assertThrowsCode('invalid_base64', static fn (): string => CanonicalJson::decodeBase64Strict('YWJ=', 'sig')); // non-canonical padding bits
    }

    public function test_parse_rfc3339_utc_and_is_lower_hex(): void
    {
        $dt = CanonicalJson::parseRfc3339Utc('2026-12-26T12:30:45Z', 'expiresAt');
        self::assertSame('2026-12-26T12:30:45Z', $dt->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('UTC', $dt->getTimezone()->getName());

        $this->assertThrowsCode('invalid_timestamp', static fn (): \DateTimeImmutable => CanonicalJson::parseRfc3339Utc('2026-12-26T12:30:45+00:00', 'ts'));
        $this->assertThrowsCode('invalid_timestamp', static fn (): \DateTimeImmutable => CanonicalJson::parseRfc3339Utc('2026-12-26T12:30:45.000Z', 'ts'));
        $this->assertThrowsCode('invalid_timestamp', static fn (): \DateTimeImmutable => CanonicalJson::parseRfc3339Utc('2026-02-30T00:00:00Z', 'ts'));

        $digest = hash('sha256', 'flexcms');
        self::assertTrue(CanonicalJson::isLowerHex($digest, 64));
        self::assertFalse(CanonicalJson::isLowerHex(strtoupper($digest), 64));
        self::assertFalse(CanonicalJson::isLowerHex(substr($digest, 0, 63), 64));
        self::assertFalse(CanonicalJson::isLowerHex(str_repeat('g', 64), 64));
    }

    /**
     * @param  callable(): mixed  $fn
     */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected TrustException with errorCode '{$expectedCode}'.");
        } catch (TrustException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
