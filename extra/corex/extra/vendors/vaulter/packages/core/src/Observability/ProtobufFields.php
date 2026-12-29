<?php

declare(strict_types=1);

namespace Vaulter\Observability;

use Packman\Attributes\Internal;

/** Wire types used in OTLP trace export. */
#[Internal]
final class ProtobufFields
{
    public static function lengthDelimitedField(int $fieldNumber, string $bytes): string
    {
        return self::varint(($fieldNumber << 3) | 2)
            .self::varint(strlen($bytes))
            .$bytes;
    }

    public static function varintField(int $fieldNumber, int $value): string
    {
        return self::varint(($fieldNumber << 3) | 0).self::varint($value);
    }

    public static function fixed64Field(int $fieldNumber, int $value): string
    {
        return self::varint(($fieldNumber << 3) | 1).pack('P', $value);
    }

    public static function fixed32Field(int $fieldNumber, int $value): string
    {
        return self::varint(($fieldNumber << 3) | 5).pack('V', $value);
    }

    public static function doubleField(int $fieldNumber, float $value): string
    {
        return self::varint(($fieldNumber << 3) | 1).pack('e', $value);
    }

    private static function varint(int $value): string
    {
        $bytes = '';
        $remaining = $value;
        while (($remaining & ~0x7F) !== 0) {
            $bytes .= chr(($remaining & 0x7F) | 0x80);
            $remaining = ($remaining >> 7) & (PHP_INT_MAX >> 6);
        }

        return $bytes.chr($remaining & 0x7F);
    }
}
