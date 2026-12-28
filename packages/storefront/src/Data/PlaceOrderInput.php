<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PlaceOrderInput
{
    /**
     * @param  array{minor: string, currency: string}  $expectedTotal
     */
    private function __construct(
        public string $cartId,
        public int $cartVersion,
        public string $offerId,
        public string $termsHash,
        public array $expectedTotal,
        public string $clientKey,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     */
    public static function fromArray(array $body, string $key): self
    {
        $cartId = $body['cartId'] ?? null;
        $cartVersion = $body['cartVersion'] ?? null;
        $offerId = $body['offerId'] ?? null;
        $termsHash = $body['termsHash'] ?? null;
        $money = $body['expectedTotal'] ?? null;
        if (count($body) !== 5 || ! is_string($cartId) || ! Str::isUuid($cartId)
            || ! is_string($offerId) || ! Str::isUuid($offerId)
            || ! is_int($cartVersion) || $cartVersion < 1
            || ! is_string($termsHash) || preg_match('/\A[a-f0-9]{64}\z/', $termsHash) !== 1
            || ! is_array($money) || count($money) !== 2 || ($money['currency'] ?? null) !== 'RUB'
            || ! is_string($money['minor'] ?? null) || preg_match('/\A(0|[1-9]\d{0,17})\z/', $money['minor']) !== 1
            || ! Str::isUuid($key)) {
            throw new InvalidArgumentException('invalid_input');
        }

        return new self(
            cartId: $cartId,
            cartVersion: $cartVersion,
            offerId: $offerId,
            termsHash: $termsHash,
            expectedTotal: ['minor' => $money['minor'], 'currency' => 'RUB'],
            clientKey: $key,
        );
    }
}
