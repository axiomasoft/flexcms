<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Json;

use BackedEnum;
use Brick\Math\BigInteger;
use Generator;
use JsonException;
use JsonSerializable;
use UnitEnum;

/**
 * Pure-PHP RFC 8785 JSON Canonicalization Scheme (JCS) encoder using Dragon4
 * exact IEEE-754 binary64 round-to-even formatting with zero global INI mutations.
 */
final class JcsCanonicalizer
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->canonicalizeValue(StreamingJsonLexer::scan($json, $zeroFloat), $zeroFloat);
    }

    /**
     * Canonicalizes an arbitrary PHP value directly according to RFC 8785 without passing
     * floats through json_encode() so serialize_precision cannot corrupt binary64 leaves.
     */
    public function canonicalizeValue(mixed $value, bool $zeroFloat = false): string
    {
        // As in the lexer, yield from delegates traversal without consuming a call frame per level.
        return $this->encodeValue($value, $zeroFloat, 0)->getReturn();
    }

    /** @return Generator<never, never, void, string> */
    private function encodeValue(mixed $value, bool $zeroFloat, int $depth): Generator
    {
        if ($value === null || is_bool($value) || is_string($value)) {
            return json_encode($value, self::JSON_FLAGS);
        }

        if (is_int($value) || is_float($value)) {
            if (is_int($value) && $value >= -self::MAX_SAFE_INTEGER && $value <= self::MAX_SAFE_INTEGER) {
                return (string) $value;
            }
            if ($zeroFloat && is_finite($value)) {
                throw new JsonException('JSON numbers must be safe integers when zeroFloat is enabled. Encode exact decimals as strings.');
            }

            return self::formatEcmaNumber((float) $value);
        }

        if ($value instanceof BackedEnum) {
            return yield from $this->encodeValue($value->value, $zeroFloat, $depth);
        }

        if ($value instanceof UnitEnum) {
            throw new JsonException('Non-backed enums cannot be serialized to JSON.');
        }

        if ($depth >= StreamingJsonLexer::MAX_DEPTH) {
            throw new JsonException('JSON nesting limit exceeded.');
        }

        if ($value instanceof JsonSerializable) {
            return yield from $this->encodeValue($value->jsonSerialize(), $zeroFloat, $depth + 1);
        }

        if ($value instanceof JsonObject) {
            return yield from $this->encodeObject($value->members, $zeroFloat, $depth + 1);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                $items = [];
                foreach ($value as $item) {
                    $items[] = yield from $this->encodeValue($item, $zeroFloat, $depth + 1);
                }

                return '['.implode(',', $items).']';
            }

            return yield from $this->encodeObject($value, $zeroFloat, $depth + 1);
        }

        if (is_object($value)) {
            return yield from $this->encodeObject(get_object_vars($value), $zeroFloat, $depth + 1);
        }

        throw new JsonException('Unsupported PHP value type for JSON canonicalization.');
    }

    /**
     * @param  array<array-key, mixed>  $entries
     * @return Generator<never, never, void, string>
     */
    private function encodeObject(array $entries, bool $zeroFloat, int $nextDepth): Generator
    {
        // Evaluate JsonSerializable members in input order, then order the results by UTF-16 name.
        $members = [];
        foreach ($entries as $key => $member) {
            $name = (string) $key;
            $sortKey = mb_convert_encoding($name, 'UTF-16BE', 'UTF-8');
            $members[$sortKey] = json_encode($name, self::JSON_FLAGS).':'.(yield from $this->encodeValue($member, $zeroFloat, $nextDepth));
        }
        ksort($members, SORT_STRING);

        return '{'.implode(',', $members).'}';
    }

    /**
     * Pure RFC 8785 §3.2.2.3 / ECMA-262 §6.1.6.1.20 Number::toString without mutating PHP INI.
     */
    public static function formatEcmaNumber(float $value): string
    {
        if (! is_finite($value)) {
            throw new JsonException('RFC 8785 forbids NaN and Infinity.');
        }
        if ($value === 0.0) {
            return '0';
        }

        $sign = $value < 0.0 ? '-' : '';
        $abs = abs($value);

        // O(1) fast path for exact safe integers in [1, 2^53)
        if ($abs <= self::MAX_SAFE_INTEGER) {
            $asInt = (int) $abs;
            if ((float) $asInt === $abs) {
                return $sign.(string) $asInt;
            }
        }

        // Unpack IEEE-754 big-endian binary64 bits
        /** @var array{hi: int, lo: int} $bits */
        $bits = unpack('Nhi/Nlo', pack('E', $abs));
        $biasedExp = ($bits['hi'] >> 20) & 0x7FF;
        $frac = (($bits['hi'] & 0xFFFFF) << 32) | $bits['lo'];

        if ($biasedExp === 0) {
            $mantissa = $frac;
            $e2 = -1074;
            $highestBit = strlen(decbin($mantissa)) - 1;
        } else {
            $mantissa = (1 << 52) | $frac;
            $e2 = $biasedExp - 1075;
            $highestBit = 52;
        }

        $even = ($mantissa & 1) === 0;
        $lowerHalfStep = ($frac === 0 && $biasedExp > 1);

        // Exact Dragon4 scaled rational: value = r / s, margins = mPlus / s, mMinus / s
        if ($e2 >= 0) {
            if ($lowerHalfStep) {
                $r = BigInteger::of($mantissa)->shiftedLeft($e2 + 2);
                $s = BigInteger::of(4);
                $mPlus = BigInteger::one()->shiftedLeft($e2 + 1);
                $mMinus = BigInteger::one()->shiftedLeft($e2);
            } else {
                $r = BigInteger::of($mantissa)->shiftedLeft($e2 + 1);
                $s = BigInteger::of(2);
                $mPlus = BigInteger::one()->shiftedLeft($e2);
                $mMinus = $mPlus;
            }
        } else {
            if ($lowerHalfStep) {
                $r = BigInteger::of($mantissa)->shiftedLeft(2);
                $s = BigInteger::one()->shiftedLeft(-$e2 + 2);
                $mPlus = BigInteger::of(2);
                $mMinus = BigInteger::one();
            } else {
                $r = BigInteger::of($mantissa)->shiftedLeft(1);
                $s = BigInteger::one()->shiftedLeft(-$e2 + 1);
                $mPlus = BigInteger::one();
                $mMinus = BigInteger::one();
            }
        }

        // Estimate decimal exponent k such that value = 0.<digits> * 10^k
        $k = (int) ceil(($e2 + $highestBit) * 0.3010299956639812);
        if ($k > 0) {
            $s = $s->multipliedBy(BigInteger::of(10)->power($k));
        } elseif ($k < 0) {
            $scale = BigInteger::of(10)->power(-$k);
            $r = $r->multipliedBy($scale);
            $mPlus = $mPlus->multipliedBy($scale);
            $mMinus = $mMinus->multipliedBy($scale);
        }

        // Exact boundary adjustment (at most 1-2 iterations)
        while (true) {
            $cmp = $r->plus($mPlus)->compareTo($s);
            if ($even ? $cmp >= 0 : $cmp > 0) {
                $k++;
                $s = $s->multipliedBy(10);
            } else {
                break;
            }
        }
        while (true) {
            $cmpLow = $r->plus($mPlus)->multipliedBy(10)->compareTo($s);
            if ($even ? $cmpLow < 0 : $cmpLow <= 0) {
                $k--;
                $r = $r->multipliedBy(10);
                $mPlus = $mPlus->multipliedBy(10);
                $mMinus = $mMinus->multipliedBy(10);
            } else {
                break;
            }
        }

        // Emit shortest round-trip significant digits with round-to-even tie breaking
        $digits = '';
        while (true) {
            $r = $r->multipliedBy(10);
            $mPlus = $mPlus->multipliedBy(10);
            $mMinus = $mMinus->multipliedBy(10);

            [$qBig, $r] = $r->quotientAndRemainder($s);
            $q = $qBig->toInt();

            $cmpLow = $r->compareTo($mMinus);
            $low = $even ? $cmpLow <= 0 : $cmpLow < 0;

            $cmpHigh = $r->plus($mPlus)->compareTo($s);
            $high = $even ? $cmpHigh >= 0 : $cmpHigh > 0;

            if (! $low && ! $high) {
                $digits .= (string) $q;

                continue;
            }
            if (! $high) {
                $digits .= (string) $q;
            } elseif (! $low) {
                $digits .= (string) ($q + 1);
            } else {
                $tie = $r->shiftedLeft(1)->compareTo($s);
                if ($tie < 0 || ($tie === 0 && ($q & 1) === 0)) {
                    $digits .= (string) $q;
                } else {
                    $digits .= (string) ($q + 1);
                }
            }
            break;
        }

        // ECMA-262 §6.1.6.1.20 formatting: fixed for [1e-6, 1e21), scientific otherwise
        $len = strlen($digits);
        if ($len <= $k && $k <= 21) {
            return $sign.$digits.str_repeat('0', $k - $len);
        }
        if ($k > 0 && $k <= 21) {
            return $sign.substr($digits, 0, $k).'.'.substr($digits, $k);
        }
        if ($k > -6 && $k <= 0) {
            return $sign.'0.'.str_repeat('0', -$k).$digits;
        }

        $exp = $k - 1;
        $expStr = ($exp >= 0 ? 'e+' : 'e').$exp;

        return $len === 1
            ? $sign.$digits.$expStr
            : $sign.$digits[0].'.'.substr($digits, 1).$expStr;
    }
}
