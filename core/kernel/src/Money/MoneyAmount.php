<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use Stringable;

/**
 * Immutable exact monetary value represented strictly as 64-bit integer minor units plus
 * ISO 4217 currency code, delegating all arithmetic to brick/math with zero floats.
 */
final readonly class MoneyAmount implements Stringable
{
    /** @var array<string, int<0, 3>> */
    private const array ISO_4217_SCALES = [
        'AED' => 2, 'AMD' => 2, 'ARS' => 2, 'AUD' => 2, 'AZN' => 2, 'BGN' => 2,
        'BHD' => 3, 'BRL' => 2, 'BYN' => 2, 'CAD' => 2, 'CHF' => 2, 'CLP' => 0,
        'CNY' => 2, 'CZK' => 2, 'DKK' => 2, 'EGP' => 2, 'EUR' => 2, 'GBP' => 2,
        'GEL' => 2, 'HKD' => 2, 'HUF' => 2, 'IDR' => 2, 'ILS' => 2, 'INR' => 2,
        'ISK' => 0, 'JOD' => 3, 'JPY' => 0, 'KGS' => 2, 'KRW' => 0, 'KWD' => 3,
        'KZT' => 2, 'MDL' => 2, 'MXN' => 2, 'NOK' => 2, 'NZD' => 2, 'OMR' => 3,
        'PLN' => 2, 'RON' => 2, 'RSD' => 2, 'RUB' => 2, 'SAR' => 2, 'SEK' => 2,
        'SGD' => 2, 'THB' => 2, 'TJS' => 2, 'TMT' => 2, 'TND' => 3, 'TRY' => 2,
        'UAH' => 2, 'UGX' => 0, 'USD' => 2, 'UZS' => 2, 'VND' => 0, 'XAF' => 0,
        'XOF' => 0, 'XPF' => 0, 'ZAR' => 2,
    ];

    public string $currency;

    /** @var int<0, 3> */
    public int $scale;

    public function __construct(
        public int $minorUnits,
        string $currency,
    ) {
        $normalized = strtoupper(trim($currency));
        $scale = self::ISO_4217_SCALES[$normalized] ?? null;
        if ($scale === null) {
            throw new InvalidArgumentException(sprintf('Unsupported or invalid ISO 4217 currency "%s".', $currency));
        }

        $this->currency = $normalized;
        $this->scale = $scale;
    }

    public static function ofMinor(int|string|float $minorUnits, string $currency): self
    {
        return new self(ZeroFloatAssertion::parseMinorUnitsInt($minorUnits), $currency);
    }

    public static function fromDecimal(string $decimalAmount, string $currency): self
    {
        $zero = self::zero($currency);
        $decimal = ZeroFloatAssertion::parseExactDecimal($decimalAmount, $zero->scale, 'decimalAmount');

        try {
            $minor = $decimal->getUnscaledValue()->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException(sprintf(
                'Amount "%s" %s overflows 64-bit integer minor units.',
                $decimalAmount,
                $zero->currency,
            ), 0, $e);
        }

        return new self($minor, $zero->currency);
    }

    public static function zero(string $currency): self
    {
        return new self(0, $currency);
    }

    /**
     * @return int<0, 3>
     */
    public static function scaleForCurrency(string $currency): int
    {
        $normalized = strtoupper(trim($currency));
        $scale = self::ISO_4217_SCALES[$normalized] ?? null;
        if ($scale === null) {
            throw new InvalidArgumentException(sprintf('Unsupported or invalid ISO 4217 currency "%s".', $currency));
        }

        return $scale;
    }

    public function minorUnits(): int
    {
        return $this->minorUnits;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    /**
     * @return int<0, 3>
     */
    public function scale(): int
    {
        return $this->scale;
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        try {
            $sum = BigInteger::of($this->minorUnits)->plus($other->minorUnits)->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('MoneyAmount addition overflows 64-bit integer range.', 0, $e);
        }

        return new self($sum, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        try {
            $diff = BigInteger::of($this->minorUnits)->minus($other->minorUnits)->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('MoneyAmount subtraction overflows 64-bit integer range.', 0, $e);
        }

        return new self($diff, $this->currency);
    }

    public function multipliedBy(int|string|float $factor, RoundingMode $roundingMode = RoundingMode::HalfUp): self
    {
        ZeroFloatAssertion::assertNoFloat($factor, 'factor');

        $raw = is_int($factor) ? (string) $factor : trim($factor);
        if (preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/D', $raw) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid multiplication factor "%s".', $raw));
        }

        try {
            $scaled = BigDecimal::of($this->minorUnits)
                ->multipliedBy(BigDecimal::of($raw))
                ->toScale(0, $roundingMode)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('MoneyAmount multiplication failed or overflowed 64-bit range.', 0, $e);
        }

        return new self($scaled, $this->currency);
    }

    public function percentageBps(int $basisPoints, RoundingMode $roundingMode = RoundingMode::HalfUp): self
    {
        try {
            $result = BigDecimal::of($this->minorUnits)
                ->multipliedBy($basisPoints)
                ->dividedBy(10_000, 0, $roundingMode)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('MoneyAmount percentage calculation overflowed 64-bit range.', 0, $e);
        }

        return new self($result, $this->currency);
    }

    public function includedPartBps(int $basisPoints, RoundingMode $roundingMode = RoundingMode::HalfUp): self
    {
        if ($basisPoints < 0) {
            throw new InvalidArgumentException('Basis points must be non-negative.');
        }

        try {
            $divisor = BigDecimal::of($basisPoints)->plus(10_000);
            $result = BigDecimal::of($this->minorUnits)
                ->multipliedBy($basisPoints)
                ->dividedBy($divisor, 0, $roundingMode)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('MoneyAmount included-part calculation overflowed 64-bit range.', 0, $e);
        }

        return new self($result, $this->currency);
    }

    /**
     * Allocates this MoneyAmount across integer ratio weights without losing or inventing minor units.
     *
     * @param  array<mixed>  $ratios
     * @return non-empty-list<self>
     */
    public function allocate(array $ratios): array
    {
        if ($ratios === [] || ! array_is_list($ratios)) {
            throw new InvalidArgumentException('Allocation requires a non-empty list of non-negative integer ratios.');
        }

        $totalWeight = BigInteger::zero();
        foreach ($ratios as $ratio) {
            if (! is_int($ratio) || $ratio < 0) {
                throw new InvalidArgumentException('Allocation ratios must be non-negative integers.');
            }
            $totalWeight = $totalWeight->plus($ratio);
        }

        if ($totalWeight->isZero()) {
            throw new InvalidArgumentException('Sum of allocation ratios must be strictly positive.');
        }

        $totalMinor = BigInteger::of($this->minorUnits);
        $sign = $totalMinor->isNegative() ? -1 : 1;
        $absTotal = $totalMinor->abs();

        $shares = [];
        $allocated = BigInteger::zero();
        foreach ($ratios as $ratio) {
            $share = $absTotal->multipliedBy($ratio)->dividedBy($totalWeight, RoundingMode::Down);
            $shares[] = $share;
            $allocated = $allocated->plus($share);
        }

        $remainder = $absTotal->minus($allocated)->toInt();
        $result = [];
        foreach ($ratios as $index => $ratio) {
            $unit = $shares[$index];
            if ($remainder > 0 && $ratio > 0) {
                $unit = $unit->plus(1);
                $remainder--;
            }

            try {
                $signedMinor = $sign < 0 ? $unit->negated()->toInt() : $unit->toInt();
            } catch (MathException $e) {
                throw new InvalidArgumentException('Allocated share overflows 64-bit integer range.', 0, $e);
            }

            $result[] = new self($signedMinor, $this->currency);
        }

        return $result;
    }

    public function negate(): self
    {
        try {
            $negated = BigInteger::of($this->minorUnits)->negated()->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException('Negating MoneyAmount overflows 64-bit integer range.', 0, $e);
        }

        return new self($negated, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minorUnits === 0;
    }

    public function isPositive(): bool
    {
        return $this->minorUnits > 0;
    }

    public function isNegative(): bool
    {
        return $this->minorUnits < 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minorUnits === $other->minorUnits;
    }

    public function compareTo(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->minorUnits <=> $other->minorUnits;
    }

    public function toDecimalString(): string
    {
        return BigDecimal::ofUnscaledValue($this->minorUnits, $this->scale)->__toString();
    }

    public function __toString(): string
    {
        return $this->toDecimalString().' '.$this->currency;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException(sprintf(
                'Currency mismatch: cannot combine %s and %s.',
                $this->currency,
                $other->currency,
            ));
        }
    }
}
