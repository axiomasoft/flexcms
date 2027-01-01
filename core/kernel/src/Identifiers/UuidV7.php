<?php

declare(strict_types=1);

namespace Flex\Kernel\Identifiers;

use Flex\Sdk\ValueObjects\UuidV7 as Identifier;
use InvalidArgumentException;

final class UuidV7
{
    public const string PATTERN = Identifier::PATTERN;

    private static int $lastMs = 0;

    private static int $lastRandA = 0;

    public static function isValid(string $value): bool
    {
        return Identifier::isValid($value);
    }

    public static function assertValid(string $value, string $label = 'UUIDv7'): string
    {
        if (! self::isValid($value)) {
            throw new InvalidArgumentException(sprintf('Invalid %s "%s".', $label, $value));
        }

        return $value;
    }

    /**
     * Generates a strictly monotonic RFC 9562 UUIDv7 (Method 1: 12-bit rand_a sub-ms counter).
     */
    public static function generate(): string
    {
        [$subSec, $sec] = explode(' ', microtime(false));
        $ms = ((int) $sec) * 1000 + (int) floor(((float) $subSec) * 1000);

        if ($ms > self::$lastMs) {
            self::$lastMs = $ms;
            self::$lastRandA = random_int(0, 0x0FFF);
        } else {
            // Clock same or stepped backward: increment 12-bit counter (overflow advances ms by 1)
            self::$lastRandA++;
            if (self::$lastRandA > 0x0FFF) {
                self::$lastMs++;
                self::$lastRandA = 0;
            }
            $ms = self::$lastMs;
        }

        $timeHex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT);
        $verRandA = str_pad(dechex(0x7000 | (self::$lastRandA & 0x0FFF)), 4, '0', STR_PAD_LEFT);

        $randB = random_bytes(8);
        $randB[0] = chr((ord($randB[0]) & 0x3F) | 0x80);
        $randBHex = bin2hex($randB);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($timeHex, 0, 8),
            substr($timeHex, 8, 4),
            $verRandA,
            substr($randBHex, 0, 4),
            substr($randBHex, 4, 12),
        );
    }
}
