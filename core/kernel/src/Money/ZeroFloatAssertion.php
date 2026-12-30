<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Zero-float input validation helpers backed by exact arbitrary-precision arithmetic.
 */
final class ZeroFloatAssertion
{
    private const string DECIMAL_PATTERN = '/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/D';

    private const string INT_PATTERN = '/\A-?(?:0|[1-9][0-9]*)\z/D';

    /** @phpstan-assert !float $value */
    public static function assertNoFloat(mixed $value, string $field = 'amount'): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException(sprintf(
                'Floating-point values are forbidden for "%s"; supply int minor units or an exact decimal string.',
                $field,
            ));
        }
    }

    public static function assertNoFloatsRecursive(mixed $value, string $path = '$'): void
    {
        $visited = [];
        self::scanNoFloats($value, $path, $visited);
    }

    /**
     * @param  array<int, true>  $visited
     */
    private static function scanNoFloats(mixed $value, string $path, array &$visited): void
    {
        self::assertNoFloat($value, $path);

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::scanNoFloats($item, $path.'.'.(string) $key, $visited);
            }

            return;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);
            if (isset($visited[$id])) {
                return;
            }
            $visited[$id] = true;

            foreach ((array) $value as $prop => $propValue) {
                $propKey = (string) $prop;
                $nullPos = strrpos($propKey, "\0");
                $name = $nullPos !== false ? substr($propKey, $nullPos + 1) : $propKey;
                self::scanNoFloats($propValue, $path.'->'.$name, $visited);
            }
        }
    }

    public static function parseExactDecimal(mixed $value, int $scale, string $field = 'amount'): BigDecimal
    {
        self::assertNoFloat($value, $field);

        if ($scale < 0) {
            throw new InvalidArgumentException(sprintf('"%s" scale must be non-negative; got %d.', $field, $scale));
        }

        if (! is_int($value) && ! is_string($value)) {
            throw new InvalidArgumentException(sprintf('"%s" must be an int or decimal string.', $field));
        }

        $raw = is_int($value) ? (string) $value : trim($value);
        if (preg_match(self::DECIMAL_PATTERN, $raw) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" value "%s" is not a valid decimal literal.', $field, $raw));
        }

        try {
            return BigDecimal::of($raw)->toScale($scale, RoundingMode::Unnecessary);
        } catch (MathException $e) {
            throw new InvalidArgumentException(sprintf(
                '"%s" value "%s" exceeds allowed scale %d without rounding.',
                $field,
                $raw,
                $scale,
            ), 0, $e);
        }
    }

    public static function parseMinorUnitsInt(mixed $value, string $field = 'minorUnits'): int
    {
        self::assertNoFloat($value, $field);

        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || preg_match(self::INT_PATTERN, trim($value)) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" must be an exact signed 64-bit integer.', $field));
        }

        try {
            return BigInteger::of(trim($value))->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException(sprintf('"%s" value "%s" overflows 64-bit integer range.', $field, $value), 0, $e);
        }
    }
}
