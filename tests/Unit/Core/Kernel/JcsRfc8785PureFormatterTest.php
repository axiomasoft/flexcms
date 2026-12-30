<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Json\DuplicateJsonKeyException;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Json\JsonObject;
use FlexCMS\Kernel\Json\StreamingJsonLexer;
use JsonException;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JcsRfc8785PureFormatterTest extends TestCase
{
    public function test_rfc8785_appendix_b_vectors_and_utf16be_sorting_without_mutating_serialize_precision(): void
    {
        $originalPrecision = ini_get('serialize_precision');
        ini_set('serialize_precision', '14');

        try {
            $jcs = new JcsCanonicalizer;

            // Complete RFC 8785 Appendix B bit-pattern vectors + ECMA-262 §6.1.6.1.20 boundary vectors
            $appendixBHexVectors = [
                'x0000000000000000' => '0',
                'x8000000000000000' => '0',
                'x0000000000000001' => '5e-324',
                'x8000000000000001' => '-5e-324',
                'x7fefffffffffffff' => '1.7976931348623157e+308',
                'xffefffffffffffff' => '-1.7976931348623157e+308',
                'x4340000000000000' => '9007199254740992',
                'xc340000000000000' => '-9007199254740992',
                'x4430000000000000' => '295147905179352830000',
                'x44b52d02c7e14af5' => '9.999999999999997e+22',
                'x44b52d02c7e14af6' => '1e+23',
                'x44b52d02c7e14af7' => '1.0000000000000001e+23',
                'x444b1ae4d6e2ef4e' => '999999999999999700000',
                'x444b1ae4d6e2ef4f' => '999999999999999900000',
                'x444b1ae4d6e2ef50' => '1e+21',
                'x3eb0c6f7a0b5ed8c' => '9.999999999999997e-7',
                'x3eb0c6f7a0b5ed8d' => '0.000001',
                'x41b3de4355555553' => '333333333.3333332',
                'x41b3de4355555554' => '333333333.33333325',
                'x41b3de4355555555' => '333333333.3333333',
                'x41b3de4355555556' => '333333333.3333334',
                'x41b3de4355555557' => '333333333.33333343',
                'xbecbf647612f3696' => '-0.0000033333333333333333',
                'x43143ff3c1cb0959' => '1424953923781206.2',
                'x3fd3333333333333' => '0.3',
                'x4000000000000000' => '2',
            ];

            foreach ($appendixBHexVectors as $prefixedHex => $expectedStr) {
                $hex = substr($prefixedHex, 1);
                $binary = hex2bin($hex);
                self::assertIsString($binary);
                $unpacked = unpack('Evalue', $binary);
                self::assertIsArray($unpacked);
                $floatVal = $unpacked['value'];
                self::assertIsFloat($floatVal);

                self::assertSame(
                    $expectedStr,
                    JcsCanonicalizer::formatEcmaNumber($floatVal),
                    "formatEcmaNumber mismatch for hex {$hex}",
                );
                self::assertSame(
                    $expectedStr,
                    $jcs->canonicalizeValue($floatVal),
                    "canonicalizeValue mismatch under serialize_precision=14 for hex {$hex}",
                );
            }

            // Exact float > 14 decimal digits passed through canonicalizeValue() must NOT be truncated by serialize_precision=14
            $serializable = new class implements JsonSerializable
            {
                /** @return array<string, mixed> */
                public function jsonSerialize(): array
                {
                    return ['z' => 123456789012345.0, 'a' => new stdClass];
                }
            };
            $unpacked = unpack('E', (string) hex2bin('43143ff3c1cb0959'));
            self::assertIsArray($unpacked);
            self::assertSame(
                '{"arr":[123456789012345,1424953923781206.2],"nested":{"a":{},"z":123456789012345},"obj":{"x":0}}',
                $jcs->canonicalizeValue([
                    'obj' => new JsonObject(['x' => -0.0]),
                    'nested' => $serializable,
                    'arr' => [123456789012345.0, $unpacked[1]],
                ]),
            );

            $numberVectors = [
                '0' => 0.0,
                '-0.0' => -0.0,
                '1e-6' => 1e-6,
                '1e-7' => 1e-7,
                '1e20' => 1e20,
                '1e21' => 1e21,
                '5e-324' => 5e-324,
                '0.3' => 0.3,
                '333333333.33333329' => 333333333.33333329,
                '1e30' => 1e30,
                '4.50' => 4.50,
                '2e-3' => 2e-3,
                '0.000000000000000000000000001' => 1e-27,
                '1.7976931348623157e+308' => PHP_FLOAT_MAX,
                '9007199254740991' => 9007199254740991.0,
                '9007199254740992' => 9007199254740992.0,
                '-9007199254740991' => -9007199254740991.0,
                '100000000000000000000' => 100000000000000000000.0,
            ];

            $expected = [
                '0' => '0',
                '-0.0' => '0',
                '1e-6' => '0.000001',
                '1e-7' => '1e-7',
                '1e20' => '100000000000000000000',
                '1e21' => '1e+21',
                '5e-324' => '5e-324',
                '0.3' => '0.3',
                '333333333.33333329' => '333333333.3333333',
                '1e30' => '1e+30',
                '4.50' => '4.5',
                '2e-3' => '0.002',
                '0.000000000000000000000000001' => '1e-27',
                '1.7976931348623157e+308' => '1.7976931348623157e+308',
                '9007199254740991' => '9007199254740991',
                '9007199254740992' => '9007199254740992',
                '-9007199254740991' => '-9007199254740991',
                '100000000000000000000' => '100000000000000000000',
            ];

            foreach ($numberVectors as $label => $floatVal) {
                self::assertSame(
                    $expected[$label],
                    JcsCanonicalizer::formatEcmaNumber($floatVal),
                    "Mismatch for vector {$label}",
                );
            }

            // RFC 8785 §3.2.2.3 document vector
            $rfcNumbersJson = '{"numbers":[333333333.33333329,1E30,4.50,2e-3,0.000000000000000000000000001,-0.0,1e-6,1e-7,1e20,1e21,5e-324,0.3]}';
            self::assertSame(
                '{"numbers":[333333333.3333333,1e+30,4.5,0.002,1e-27,0,0.000001,1e-7,100000000000000000000,1e+21,5e-324,0.3]}',
                $jcs->canonicalize($rfcNumbersJson),
            );

            // RFC 8785 §3.2.3 UTF-16BE key sorting including surrogate pairs (U+1F600 must sort BEFORE U+FB33)
            $sortingJson = '{"\u20ac":"Euro Sign","\r":"Carriage Return","1":"One","\u0080":"Control","\ufb33":"Hebrew Letter Dalet With Dagesh","\ud83d\ude00":"Emoji: Grinning Face","ö":"Latin Small Letter O With Diaeresis"}';
            $canonicalSorted = $jcs->canonicalize($sortingJson);
            self::assertSame(
                '{"\r":"Carriage Return","1":"One","'."\u{0080}".'":"Control","ö":"Latin Small Letter O With Diaeresis","€":"Euro Sign","😀":"Emoji: Grinning Face","דּ":"Hebrew Letter Dalet With Dagesh"}',
                $canonicalSorted,
            );

            // RFC 8785 §3.2.2.2 control char escaping (0x00..0x1F lowercase hex, unescaped /)
            self::assertSame('{"c":"\u0000\b\t\n\u000b\f\r/"}', $jcs->canonicalize('{"c":"\u0000\b\t\n\u000B\f\r\/"}'));

            // Verify zero INI mutation occurred during canonicalization
            self::assertSame('14', ini_get('serialize_precision'));

            // Digest helper round-trip
            $digest = JcsDigest::ofCanonical($canonicalSorted);
            self::assertTrue($digest->equals(new JcsDigest(JcsDigest::PREFIX.hash('sha256', $canonicalSorted))));
        } finally {
            if ($originalPrecision !== false) {
                ini_set('serialize_precision', $originalPrecision);
            }
        }
    }

    public function test_canonicalize_value_with_zero_float_rejects_floats_and_accepts_safe_integers(): void
    {
        $jcs = new JcsCanonicalizer;

        self::assertSame('{"a":1,"b":[2,3]}', $jcs->canonicalizeValue(['b' => [2, 3], 'a' => 1], zeroFloat: true));

        $this->expectException(JsonException::class);
        $jcs->canonicalizeValue(['amount' => 1.0], zeroFloat: true);
    }

    public function test_member_values_are_evaluated_in_input_order_and_emitted_in_utf16_order(): void
    {
        $sequence = new class implements JsonSerializable
        {
            private int $calls = 0;

            public function jsonSerialize(): int
            {
                return ++$this->calls;
            }
        };
        $members = ['דּ' => $sequence, '😀' => $sequence, 0 => new JsonObject([])];

        self::assertSame('{"0":{},"😀":2,"דּ":1}', (new JcsCanonicalizer)->canonicalizeValue($members));
    }

    public function test_php_integer_outside_safe_range_rounds_to_binary64_unless_zero_float_is_required(): void
    {
        $jcs = new JcsCanonicalizer;
        $values = [9_007_199_254_740_993, -9_007_199_254_740_993];
        self::assertSame('[9007199254740992,-9007199254740992]', $jcs->canonicalizeValue($values));

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('safe integers');
        $jcs->canonicalizeValue($values, zeroFloat: true);
    }

    public function test_nested_php_values_respect_the_container_depth_limit(): void
    {
        $depth = StreamingJsonLexer::MAX_DEPTH;
        $value = null;
        for ($i = 0; $i < $depth; $i++) {
            $value = [$value];
        }

        $jcs = new JcsCanonicalizer;
        self::assertSame(str_repeat('[', $depth).'null'.str_repeat(']', $depth), $jcs->canonicalizeValue($value));

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('JSON nesting limit exceeded.');
        $jcs->canonicalizeValue([$value]);
    }

    public function test_deep_json_preserves_the_lexer_limit_without_changing_debugger_settings(): void
    {
        $jcs = new JcsCanonicalizer;
        $depth = StreamingJsonLexer::MAX_DEPTH - 1;
        $json = str_repeat('{"a":', $depth).'null'.str_repeat('}', $depth);
        $before = ini_get('xdebug.max_nesting_level');

        self::assertSame($json, $jcs->canonicalize($json));
        self::assertSame($before, ini_get('xdebug.max_nesting_level'));

        $this->expectException(JsonException::class);
        $this->expectExceptionMessage('JSON nesting limit exceeded.');
        $jcs->canonicalize('['.$json.']');
    }

    public function test_nan_and_infinity_are_rejected_with_json_exception(): void
    {
        foreach ([NAN, INF, -INF] as $nonFinite) {
            try {
                JcsCanonicalizer::formatEcmaNumber($nonFinite);
                self::fail('Expected JsonException for non-finite IEEE-754 value.');
            } catch (JsonException) {
                self::addToAssertionCount(1);
            }
        }

        $jcs = new JcsCanonicalizer;
        $this->expectException(JsonException::class);
        $jcs->canonicalizeValue(['bad' => INF]);
    }

    public function test_duplicate_object_keys_throw_duplicate_json_key_exception(): void
    {
        $jcs = new JcsCanonicalizer;

        $this->expectException(DuplicateJsonKeyException::class);
        $jcs->canonicalize('{"a":1,"a":2}');
    }
}
