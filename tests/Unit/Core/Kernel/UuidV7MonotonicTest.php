<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Identifiers\UuidV7;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UuidV7MonotonicTest extends TestCase
{
    public function test_generates_one_thousand_valid_strictly_monotonic_uuid_v7_identifiers(): void
    {
        $previous = UuidV7::generate();
        self::assertTrue(UuidV7::isValid($previous));
        self::assertSame($previous, UuidV7::assertValid($previous));

        for ($i = 1; $i < 1000; $i++) {
            $current = UuidV7::generate();
            self::assertTrue(UuidV7::isValid($current));
            self::assertLessThan(
                0,
                strcmp($previous, $current),
                sprintf('UUIDv7 at index %d ("%s") must be strictly greater than previous ("%s").', $i, $current, $previous),
            );
            $previous = $current;
        }
    }

    public function test_rejects_uuid_v4_uppercase_and_invalid_variant_nibbles(): void
    {
        $invalid = [
            '550e8400-e29b-41d4-a716-446655440000', // UUIDv4
            '0194F3A0-0010-7000-8000-000000000010', // Uppercase
            '0194f3a0-0010-7000-7000-000000000010', // Variant 0b0111 invalid
            '0194f3a0-0010-7000-c000-000000000010', // Variant 0b1100 invalid
            '0194f3a0-0010-6000-8000-000000000010', // Version 6
            "0194f3a0-0010-7000-8000-000000000010\n", // Trailing newline
            'not-a-uuid',
            '',
        ];

        foreach ($invalid as $candidate) {
            self::assertFalse(UuidV7::isValid($candidate), sprintf('Expected "%s" to be rejected.', $candidate));

            try {
                UuidV7::assertValid($candidate, 'deal_id');
                self::fail(sprintf('Expected InvalidArgumentException for "%s".', $candidate));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('deal_id', $e->getMessage());
            }
        }
    }
}
