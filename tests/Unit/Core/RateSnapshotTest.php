<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use DateTimeImmutable;
use Flex\Intl\Currency\Data\RateSnapshot;
use Flex\Intl\Currency\Exceptions\InvalidRateException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RateSnapshotTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function invalidRates(): iterable
    {
        yield 'non-canonical code' => ['usd', '1', '2026-03-01'];
        yield 'non-unit identity' => ['USD', '1.000000000000000001', '2026-03-01'];
        yield 'zero rate' => ['JPY', '0.00', '2026-03-01'];
        yield 'precision loss' => ['JPY', '0.0000000000000000001', '2026-03-01'];
        yield 'nonexistent day' => ['JPY', '100', '2026-02-29'];
    }

    #[DataProvider('invalidRates')]
    public function test_rejects_bad_snapshots_before_import_or_conversion(string $quote, string $rate, string $date): void
    {
        $this->expectException(InvalidRateException::class);
        $this->snapshot($quote, $rate, $date);
    }

    public function test_exact_input_precision_is_preserved_in_the_receipt_payload(): void
    {
        self::assertSame('1.000', $this->snapshot('USD', '1.000', '2024-02-29')->rateDecimal);
        self::assertSame('0.000000000000000001', $this->snapshot('JPY', '0.000000000000000001', '2026-01-01')->rateDecimal);
    }

    private function snapshot(string $quote, string $rate, string $date): RateSnapshot
    {
        return new RateSnapshot(
            'rate-snapshot/1', 'USD', $quote, $rate, $date, new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'published', 'batch', '1', hash('sha256', 'rate'), 'snapshot',
        );
    }
}
