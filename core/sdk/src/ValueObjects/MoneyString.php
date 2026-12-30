<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\ValueObjects;

use InvalidArgumentException;

/**
 * Exact decimal monetary amount carried as a string plus an ISO 4217 currency code.
 *
 * Floats, exponent notation (`1e5`), whitespace, thousands separators and decimal commas
 * are rejected. Arithmetic is performed by host-side exact math, never by this SDK.
 */
final readonly class MoneyString
{
    private const string AMOUNT_PATTERN = '/^-?(0|[1-9][0-9]{0,17})(\.[0-9]{1,6})?$/D';

    private const string NEGATIVE_ZERO_PATTERN = '/^-0(\.0+)?$/D';

    private const string CURRENCY_PATTERN = '/^[A-Z]{3}$/D';

    /**
     * @throws InvalidArgumentException when the amount or the currency is not canonical
     */
    public function __construct(
        public string $amount,
        public string $currency,
    ) {
        if (preg_match(self::AMOUNT_PATTERN, $amount) !== 1) {
            throw new InvalidArgumentException(
                'MoneyString amount must be a plain decimal string (max 18 integer and 6 fraction digits, no exponent, separators or whitespace).',
            );
        }

        if (preg_match(self::NEGATIVE_ZERO_PATTERN, $amount) === 1) {
            throw new InvalidArgumentException('MoneyString amount must not be a negative zero.');
        }

        if (preg_match(self::CURRENCY_PATTERN, $currency) !== 1) {
            throw new InvalidArgumentException('MoneyString currency must be an uppercase ISO 4217 alpha-3 code.');
        }
    }

    /**
     * @throws InvalidArgumentException when the amount or the currency is not canonical
     */
    #[\NoDiscard]
    public static function of(string $amount, string $currency): self
    {
        return new self($amount, $currency);
    }

    #[\NoDiscard]
    public function isNegative(): bool
    {
        return str_starts_with($this->amount, '-');
    }
}
