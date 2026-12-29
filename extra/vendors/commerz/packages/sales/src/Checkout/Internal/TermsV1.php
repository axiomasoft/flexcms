<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Operations\Fingerprint;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Delivery\Data\PickupPointDestination;
use Commerz\Ports\Delivery\Data\SelectedPickup;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\DeliveryCharge;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Commerz\Sales\Common\Internal\CartRow;
use Commerz\Stores\Data\ChannelView;
use Commerz\Stores\Data\StoreView;
use Packman\Attributes\Internal;

/**
 * Canonical `terms.v1` representation and `execution_refs` verification for quote confirmation (C7 / D18A).
 *
 * Timestamps, request ids and stock levels are intentionally excluded from the terms hash so two identical
 * quotes calculated at different seconds yield the exact same hash, while any change to items, variants,
 * quantities, prices, adjustments, taxes, delivery method, pickup point, address, or totals changes the hash.
 */
#[Internal]
final class TermsV1
{
    public const string VERSION = 'terms.v1';

    /**
     * Canonical terms hash for a cart quote (used both by legacy `Carts::quote` → `Checkout::place`
     * verification and as the core terms payload of `ConfirmedCheckout`).
     *
     * @param  array<string, string>  $aliases  sellableRef string => public alias
     * @return array<string, mixed>
     */
    public static function fromQuote(
        CartRow $cart,
        QuoteResult $quote,
        ?ChannelView $channel = null,
        ?StoreView $store = null,
        ?SelectedPickup $selectedPickup = null,
        bool $testMode = false,
        array $aliases = [],
        string $saleTermsVersion = '1',
        string $rulesVersion = '1',
    ): array {
        $lines = [];
        foreach ($quote->lines as $index => $line) {
            $lines[] = self::line($line, $index + 1, $aliases);
        }

        $deliveryTaxes = array_values(array_filter(
            $quote->taxLines,
            static fn (TaxLine $tax): bool => $tax->target === AdjustmentTarget::Delivery,
        ));

        return [
            'schema' => self::VERSION,
            'testMode' => $testMode,
            'saleTermsVersion' => $saleTermsVersion,
            'rulesVersion' => $rulesVersion,
            'store' => $store?->code,
            'channel' => $channel !== null ? $channel->code : $cart->channel->value,
            'currency' => $cart->currency->code,
            'locale' => $cart->locale,
            'codes' => $quote->codes,
            'lines' => $lines,
            'orderAdjustments' => self::adjustments($quote->orderAdjustments),
            'delivery' => self::delivery($quote->delivery, $cart->pickupPoint, $selectedPickup),
            'deliveryAdjustments' => self::adjustments($quote->deliveryAdjustments),
            'deliveryTaxLines' => self::taxLines($deliveryTaxes),
            'shippingAddress' => $cart->shippingAddress === null ? null : self::address($cart->shippingAddress),
            'totals' => [
                'subtotalMinor' => (string) $quote->totals->subtotal->amountMinor,
                'discountTotalMinor' => (string) $quote->totals->discountTotal->amountMinor,
                'deliveryTotalMinor' => (string) $quote->totals->deliveryTotal->amountMinor,
                'taxTotalMinor' => (string) $quote->totals->taxTotal->amountMinor,
                'totalMinor' => (string) $quote->totals->total->amountMinor,
                'currency' => $quote->totals->total->currency->code,
            ],
        ];
    }

    public static function hashForQuote(CartRow $cart, QuoteResult $quote): string
    {
        return Fingerprint::of([
            'terms' => self::fromQuote($cart, $quote),
            'lines' => array_map(
                static fn (QuotedLine $line): array => [
                    'lineId' => $line->lineId,
                    'sellableRef' => (string) $line->sellable->ref,
                ],
                $quote->lines,
            ),
        ]);
    }

    /**
     * Private execution references linking logical terms to concrete store, channel, seller, pickup point record,
     * and line-id → sellable-ref bindings.
     *
     * @return array<string, mixed>
     */
    public static function executionRefs(
        StoreView $store,
        ChannelView $channel,
        QuoteResult $quote,
        ?SelectedPickup $selectedPickup = null,
        ?string $sellerRef = null,
    ): array {
        return [
            'storeId' => $store->id->value,
            'channelId' => $channel->id->value,
            'sellerRef' => $sellerRef,
            'pickupPointId' => $selectedPickup?->recordId,
            'lines' => array_map(
                static fn (QuotedLine $line): array => [
                    'lineId' => $line->lineId,
                    'sellableRef' => (string) $line->sellable->ref,
                ],
                $quote->lines,
            ),
        ];
    }

    /**
     * Strictly compares two execution_refs structures (independent of JSONB object key ordering),
     * rejecting duplicate lineIds, length mismatches, or remapped sellable refs (SilentRemap).
     *
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     */
    public static function executionRefsEqual(array $actual, array $expected): bool
    {
        foreach (['storeId', 'channelId', 'sellerRef', 'pickupPointId'] as $key) {
            if (($actual[$key] ?? null) !== ($expected[$key] ?? null)) {
                return false;
            }
        }

        $actualLines = $actual['lines'] ?? null;
        $expectedLines = $expected['lines'] ?? null;

        if (! is_array($actualLines) || ! is_array($expectedLines) || count($actualLines) !== count($expectedLines)) {
            return false;
        }

        $expectedMap = self::indexExecutionLines($expectedLines);
        $actualMap = self::indexExecutionLines($actualLines);

        if ($expectedMap === null || $actualMap === null || count($expectedMap) !== count($actualMap)) {
            return false;
        }

        return array_all($expectedMap, fn (string $sellableRef, $lineId): bool => array_key_exists($lineId, $actualMap) && $actualMap[$lineId] === $sellableRef);
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @return array<string, string>|null null when structure is invalid or contains duplicate lineIds
     */
    private static function indexExecutionLines(array $lines): ?array
    {
        $map = [];

        foreach ($lines as $entry) {
            if (! is_array($entry)) {
                return null;
            }

            $lineId = $entry['lineId'] ?? null;
            $sellableRef = $entry['sellableRef'] ?? null;

            if (! is_string($lineId) || $lineId === '' || ! is_string($sellableRef) || $sellableRef === '') {
                return null;
            }

            if (array_key_exists($lineId, $map)) {
                return null;
            }

            $map[$lineId] = $sellableRef;
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $aliases
     * @return array<string, mixed>
     */
    private static function line(QuotedLine $line, int $position, array $aliases): array
    {
        $ref = (string) $line->sellable->ref;
        $alias = isset($aliases[$ref]) && trim($aliases[$ref]) !== ''
            ? trim($aliases[$ref])
            : $line->sellable->sku;
        $options = $line->sellable->options;
        ksort($options, SORT_STRING);

        return [
            'position' => $position,
            'lineId' => $line->lineId,
            'alias' => $alias,
            'sku' => $line->sellable->sku,
            'name' => $line->sellable->name,
            'kind' => $line->sellable->kind->value,
            'requiresShipping' => $line->sellable->requiresShipping,
            'options' => $options,
            'quantity' => $line->quantity,
            'unitPriceMinor' => (string) $line->unitPrice->amountMinor,
            'taxIncluded' => $line->taxIncluded,
            'subtotalMinor' => (string) $line->subtotal->amountMinor,
            'totalMinor' => (string) $line->total->amountMinor,
            'adjustments' => self::adjustments($line->adjustments),
            'taxLines' => self::taxLines($line->taxLines),
        ];
    }

    /**
     * @param  list<Adjustment>  $adjustments
     * @return list<array<string, mixed>>
     */
    private static function adjustments(array $adjustments): array
    {
        $items = array_map(static fn (Adjustment $a): array => [
            'target' => $a->target->value,
            'amountMinor' => (string) $a->amount->amountMinor,
            'source' => $a->source,
            'explanation' => $a->explanation,
            'promotionId' => $a->promotionId,
            'couponCode' => $a->couponCode,
        ], $adjustments);

        usort($items, static fn (array $a, array $b): int => [
            $a['target'],
            $a['source'],
            $a['promotionId'] ?? '',
            $a['couponCode'] ?? '',
            $a['amountMinor'],
            $a['explanation'],
        ] <=> [
            $b['target'],
            $b['source'],
            $b['promotionId'] ?? '',
            $b['couponCode'] ?? '',
            $b['amountMinor'],
            $b['explanation'],
        ]);

        return $items;
    }

    /**
     * @param  list<TaxLine>  $taxLines
     * @return list<array<string, mixed>>
     */
    private static function taxLines(array $taxLines): array
    {
        $items = array_map(static fn (TaxLine $t): array => [
            'target' => $t->target->value,
            'code' => $t->code,
            'rateBp' => $t->rate->basisPoints,
            'amountMinor' => (string) $t->amount->amountMinor,
            'included' => $t->included,
        ], $taxLines);

        usort($items, static fn (array $a, array $b): int => [
            $a['target'],
            $a['code'],
            $a['rateBp'],
            $a['included'] ? 1 : 0,
            $a['amountMinor'],
        ] <=> [
            $b['target'],
            $b['code'],
            $b['rateBp'],
            $b['included'] ? 1 : 0,
            $b['amountMinor'],
        ]);

        return $items;
    }

    /** @return array<string, mixed>|null */
    private static function delivery(
        ?DeliveryCharge $charge,
        ?PickupPointDestination $cartPickupPoint,
        ?SelectedPickup $selectedPickup,
    ): ?array {
        if ($charge === null) {
            return null;
        }

        $pickupPoint = $selectedPickup !== null
            ? [
                'provider' => $selectedPickup->point->provider,
                'code' => $selectedPickup->point->id,
                'mode' => $selectedPickup->point->mode->value,
                'name' => $selectedPickup->point->name,
                'openingHours' => $selectedPickup->point->openingHours,
                'address' => self::address($selectedPickup->point->address),
            ]
            : self::pickupDestination($charge->pickupPoint ?? $cartPickupPoint);

        $mode = $charge->mode;
        if ($mode === null && $selectedPickup !== null) {
            $mode = $selectedPickup->mode;
        }
        if ($mode === null && $cartPickupPoint !== null) {
            $mode = $cartPickupPoint->mode;
        }

        return [
            'methodCode' => $charge->methodCode,
            'name' => $charge->name,
            'carrier' => $charge->carrier,
            'mode' => $mode?->value,
            'priceMinor' => (string) $charge->price->amountMinor,
            'taxIncluded' => $charge->taxIncluded,
            'pickupPoint' => $pickupPoint,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function pickupDestination(?PickupPointDestination $point): ?array
    {
        if ($point === null) {
            return null;
        }

        return [
            'provider' => $point->provider,
            'code' => $point->pointId,
            'mode' => $point->mode->value,
            'name' => $point->name,
            'openingHours' => null,
            'address' => self::address($point->address),
        ];
    }

    /** @return array<string, mixed> */
    private static function address(Address $address): array
    {
        return [
            'country' => $address->country,
            'region' => $address->region,
            'city' => $address->city,
            'postalCode' => $address->postalCode,
            'lines' => $address->lines,
        ];
    }
}
