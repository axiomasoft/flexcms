<?php

declare(strict_types=1);

namespace Flex\Intl\Currency\Data;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Flex\Intl\Currency\Exceptions\InvalidRateException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class RateSnapshot
{
    public function __construct(
        public string $schema,
        public string $base,
        public string $quote,
        public string $rateDecimal,
        public string $validOn,
        public DateTimeImmutable $observedAt,
        public string $source,
        public string $publicationId,
        public string $publicationRevision,
        public string $payloadSha256,
        public string $id,
    ) {
        // Imports, stored snapshots and direct conversions share these checks.
        // Keep the original decimal representation because it is part of the receipt hash.
        if ($schema !== 'rate-snapshot/1') {
            throw new InvalidRateException('Rate snapshot schema is not supported.');
        }
        if (preg_match('/\A[A-Z]{3}\z/D', $base) !== 1 || preg_match('/\A[A-Z]{3}\z/D', $quote) !== 1) {
            throw new InvalidRateException('Currency codes must contain three uppercase letters.');
        }
        if (strlen($rateDecimal) > 64 || preg_match('/\A[0-9]+(?:\.[0-9]{1,18})?\z/D', $rateDecimal) !== 1) {
            throw new InvalidRateException('Expected an exact decimal rate with at most 18 fractional digits.');
        }
        $rate = BigDecimal::of($rateDecimal);
        if (! $rate->isPositive() || ($base === $quote && ! $rate->isEqualTo(1))) {
            throw new InvalidRateException('Rates must be positive and equal to one for identical currencies.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $validOn);
        if ($date === false || $date->format('Y-m-d') !== $validOn) {
            throw new InvalidRateException('Rate valid_on must be a calendar date in YYYY-MM-DD format.');
        }
    }
}
