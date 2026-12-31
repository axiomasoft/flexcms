<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel\Support;

use Flex\Kernel\Support\TypedValue;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Stringable;

final class TypedValueTest extends TestCase
{
    public function test_field_extracts_existing_and_nullable_properties_and_rejects_missing(): void
    {
        $row = (object) ['name' => 'flex', 'empty' => null];
        self::assertSame('flex', TypedValue::field($row, 'name'));
        self::assertNull(TypedValue::field($row, 'empty'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing stored field: nope');
        TypedValue::field($row, 'nope');
    }

    public function test_text_and_nullable_text_support_lenient_and_strict_modes(): void
    {
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                return 'str-obj';
            }
        };

        self::assertSame('abc', TypedValue::text('abc'));
        self::assertSame('42', TypedValue::text(42));
        self::assertSame('str-obj', TypedValue::text($stringable));
        self::assertNull(TypedValue::nullableText(null));
        self::assertSame('abc', TypedValue::text('abc', strictString: true));

        $this->expectException(RuntimeException::class);
        TypedValue::text(42, strictString: true);
    }

    public function test_integer_and_decimal_validate_strict_boundaries(): void
    {
        self::assertSame(0, TypedValue::integer(0));
        self::assertSame(0, TypedValue::integer('-0'));
        self::assertSame(-123, TypedValue::integer('-123'));
        self::assertSame(PHP_INT_MAX, TypedValue::integer((string) PHP_INT_MAX));
        self::assertNull(TypedValue::nullableInteger(null));

        self::assertSame('0', TypedValue::decimal(0));
        self::assertSame('999999999999999999999999999', TypedValue::decimal('999999999999999999999999999'));

        foreach (['01', '1.5', '', true, 1.0, '999999999999999999999999999999'] as $bad) {
            try {
                TypedValue::integer($bad);
                self::fail('Expected RuntimeException for invalid integer.');
            } catch (RuntimeException) {
                // Expected.
            }
        }

        $this->expectException(RuntimeException::class);
        TypedValue::decimal('-5');
    }

    public function test_row_boolean_map_maps_strings_and_same_map(): void
    {
        $row = new stdClass;
        self::assertSame($row, TypedValue::row($row));
        self::assertTrue(TypedValue::boolean(true));
        self::assertTrue(TypedValue::boolean('1'));
        self::assertFalse(TypedValue::boolean('false'));
        self::assertSame(['a' => 1], TypedValue::map(['a' => 1]));
        self::assertSame(['x', '42'], TypedValue::strings(['x', 42]));
        self::assertSame([['k' => 'v']], TypedValue::maps([['k' => 'v']]));
        self::assertTrue(TypedValue::sameMap(['b' => 2, 'a' => ['y' => 1, 'x' => 0]], ['a' => ['x' => 0, 'y' => 1], 'b' => 2]));
        self::assertFalse(TypedValue::sameMap(['a' => [1, 2]], ['a' => [2, 1]]));

        $this->expectException(RuntimeException::class);
        TypedValue::map([0 => 'not-string-key']);
    }
}
