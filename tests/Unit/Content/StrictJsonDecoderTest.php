<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Content\Exceptions\ContentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

#[CoversClass(StrictJsonDecoder::class)]
final class StrictJsonDecoderTest extends TestCase
{
    public function test_decodes_valid_json_and_preserves_empty_object_vs_array(): void
    {
        $decoder = new StrictJsonDecoder;

        $decoded = $decoder->decodeObject('{"name":"Привет","count":42,"ratio":1.5,"flag":true,"nil":null,"obj":{},"arr":[],"nested":{"0":"a","1":"b"}}');

        self::assertSame('Привет', $decoded['name']);
        self::assertSame(42, $decoded['count']);
        self::assertSame(1.5, $decoded['ratio']);
        self::assertTrue($decoded['flag']);
        self::assertNull($decoded['nil']);
        self::assertInstanceOf(stdClass::class, $decoded['obj']);
        self::assertSame([], $decoded['arr']);
        self::assertInstanceOf(stdClass::class, $decoded['nested']);
    }

    public function test_normalizes_maps_and_rejects_lists(): void
    {
        $obj = new stdClass;
        $obj->a = 1;

        self::assertSame(['a' => 1], StrictJsonDecoder::normalizeMap($obj, 'invalid_map', 'bad'));
        self::assertSame([], StrictJsonDecoder::normalizeMap([], 'invalid_map', 'bad'));
        self::assertSame(['k' => 'v'], StrictJsonDecoder::normalizeMap(['k' => 'v'], 'invalid_map', 'bad'));

        $this->assertThrowsCode('invalid_map', static fn (): array => StrictJsonDecoder::normalizeMap(['not', 'map'], 'invalid_map', 'bad'));
        $this->assertThrowsCode('invalid_map', static fn (): array => StrictJsonDecoder::normalizeMap('string', 'invalid_map', 'bad'));
    }

    public function test_rejects_duplicate_keys_anywhere_in_tree(): void
    {
        $decoder = new StrictJsonDecoder;

        $this->assertThrowsCode('duplicate_json_key', static fn (): mixed => $decoder->decode('{"a":1,"a":2}'));
        $this->assertThrowsCode('duplicate_json_key', static fn (): mixed => $decoder->decode('{"outer":[{"x":1,"x":2}]}'));
    }

    public function test_rejects_invalid_utf8_nul_depth_trailing_and_non_object_root(): void
    {
        $decoder = new StrictJsonDecoder;

        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode(''));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode("{\"a\":\"\xFF\"}"));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode("{\"a\":\"x\0y\"}"));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('{"a":"x\\u0000y"}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('{"a":1} extra'));
        $this->assertThrowsCode('invalid_json', static fn (): array => $decoder->decodeObject('[]'));
        $this->assertThrowsCode('json_depth_exceeded', static fn (): mixed => $decoder->decode('[[[[]]]]', maxDepth: 2));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode("{\"s\":\"a\nb\"}"));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('{"n":1.}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('{"n":1e}'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('NaN'));
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('Infinity'));
    }

    public function test_large_integer_promotes_to_float_without_throwing(): void
    {
        $decoder = new StrictJsonDecoder;
        $value = $decoder->decode('999999999999999999999999999999');

        self::assertIsFloat($value);
    }

    public function test_rejects_oversized_payload_and_clears_internal_buffer(): void
    {
        $decoder = new StrictJsonDecoder;
        $oversized = '{"k":"'.str_repeat('a', 64).'"}';
        $this->assertThrowsCode('json_too_large', static fn (): mixed => $decoder->decode($oversized, maxBytes: 32));
        $prop = new ReflectionProperty($decoder, 'src');
        $prop->setValue($decoder, 'stale');
        $decoder->decode('{"ok":true}');
        self::assertSame('', $this->readSrcBuffer($decoder));

        $prop->setValue($decoder, 'stale');
        $this->assertThrowsCode('invalid_json', static fn (): mixed => $decoder->decode('{"broken":'));
        self::assertSame('', $this->readSrcBuffer($decoder));
    }

    private function readSrcBuffer(StrictJsonDecoder $decoder): string
    {
        $val = (new ReflectionProperty($decoder, 'src'))->getValue($decoder);
        self::assertIsString($val);

        return $val;
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsCode(string $expectedCode, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected ContentException '{$expectedCode}'.");
        } catch (ContentException $e) {
            self::assertSame($expectedCode, $e->errorCode);
        }
    }
}
