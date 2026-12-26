<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PlaceOrderInput
{
    private function __construct(
        public string $cartId,
        public int $cartVersion,
        public string $offerId,
        public string $termsHash,
        public array $expectedTotal,
        public string $clientKey,
    ) {}

    public static function fromArray(array $body, string $key): self
    {
        $money = $body['expectedTotal'] ?? null;
        if (count($body) !== 5 || ! Str::isUuid($body['cartId'] ?? null) || ! Str::isUuid($body['offerId'] ?? null)
            || ! is_int($body['cartVersion'] ?? null) || $body['cartVersion'] < 1
            || ! is_string($body['termsHash'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $body['termsHash'])
            || ! is_array($money) || count($money) !== 2 || ($money['currency'] ?? null) !== 'RUB'
            || ! is_string($money['minor'] ?? null) || ! preg_match('/\A(0|[1-9]\d{0,17})\z/', $money['minor'])
            || ! Str::isUuid($key)) {
            throw new InvalidArgumentException('invalid_input');
        }

        return new self(...$body, clientKey: $key);
    }
}
