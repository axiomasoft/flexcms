<?php

declare(strict_types=1);

namespace Flex\Intl\Currency\Internal;

use Brick\Money\Currency;
use Flex\Intl\Currency\Contracts\CurrencyMetadata;
use Flex\Intl\Currency\Data\CurrencyInfo;
use Flex\Intl\Currency\Exceptions\InvalidRateException;
use Override;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class BrickCurrencyMetadata implements CurrencyMetadata
{
    public function __construct(
        private string $metadataVersion,
    ) {}

    #[Override]
    public function get(string $currencyCode): CurrencyInfo
    {
        $code = strtoupper(trim($currencyCode));

        if ($code === '' || strlen($code) !== 3) {
            throw new InvalidRateException('Currency code must be a three-letter ISO code.');
        }

        try {
            $currency = Currency::of($code);
        } catch (Throwable) {
            throw new InvalidRateException("Unknown currency code [{$code}].");
        }

        $hash = hash('sha256', $this->metadataVersion."\0".$code."\0".$currency->getDefaultFractionDigits());

        return new CurrencyInfo(
            isoCode: $code,
            exponent: $currency->getDefaultFractionDigits(),
            name: null,
            symbol: null,
            metadataVersion: $this->metadataVersion,
            metadataHash: $hash,
        );
    }
}
