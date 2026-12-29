<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Money\Money;
use Commerz\Operations\Fingerprint;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Sellable\PricingPolicy;
use Commerz\Sellable\SellingPlan;
use Packman\Attributes\Api;

/** The agreed financial terms of a displayed quote. Persist this with the trusted server-side snapshot. */
#[Api(since: '0.1')]
final readonly class AcceptedQuoteDigest
{
    private function __construct(private string $wire) {}

    /** @throws InvalidCommand if two lines have the same id */
    public static function fromQuote(QuoteResult $quote): self
    {
        $lines = [];
        foreach ($quote->lines as $line) {
            if (isset($lines[$line->lineId])) {
                throw new InvalidCommand('lines', 'line ids must be unique');
            }

            $lines[$line->lineId] = self::line($line);
        }

        ksort($lines, SORT_STRING);
        $codes = $quote->codes;
        sort($codes, SORT_STRING);
        $delivery = $quote->delivery;

        return new self('v1:'.Fingerprint::of([
            'lines' => array_values($lines),
            'delivery' => $delivery === null ? null : [
                'method' => $delivery->methodCode,
                'carrier' => $delivery->carrier,
                'price' => self::money($delivery->price),
                'tax_included' => $delivery->taxIncluded,
            ],
            'delivery_adjustments' => self::adjustments($quote->deliveryAdjustments),
            'order_adjustments' => self::adjustments($quote->orderAdjustments),
            'tax_lines' => self::taxes($quote->taxLines),
            'codes' => $codes,
            'currency' => $quote->context->currency->code,
            'total' => self::money($quote->total),
            'due_now' => self::money($quote->dueNowAmount),
            'remaining_balance' => self::money($quote->remainingBalanceAmount),
        ]));
    }

    /** @throws InvalidCommand for a malformed or unknown digest version */
    public static function fromString(string $wire): self
    {
        if (preg_match('/\Av1:[0-9a-f]{64}\z/', $wire) !== 1) {
            throw new InvalidCommand('expectedQuoteDigest', 'expected a v1 quote digest');
        }

        return new self($wire);
    }

    public function value(): string
    {
        return $this->wire;
    }

    /** @return array{int, string} */
    private static function money(Money $money): array
    {
        return [$money->amountMinor, $money->currency->code];
    }

    /** @return array<string, mixed> */
    private static function line(QuotedLine $line): array
    {
        $unit = $line->pricePerUnit;

        return [
            'id' => $line->lineId,
            'sellable' => (string) $line->sellable->ref,
            'quantity' => $line->quantity,
            'unit_price' => self::money($line->unitPrice),
            'price_per_unit' => $unit === null ? null : [self::money($unit->amount), $unit->perUnits, $unit->unit],
            'subtotal' => self::money($line->subtotal),
            'tax_included' => $line->taxIncluded,
            'adjustments' => self::adjustments($line->adjustments),
            'tax_lines' => self::taxes($line->taxLines),
            'total' => self::money($line->total),
            'gift' => $line->isGift,
            'gift_promotion' => $line->giftPromotionId,
            'selling_plan' => $line->sellingPlan === null ? null : self::plan($line->sellingPlan),
        ];
    }

    /**
     * @param  list<Adjustment>  $adjustments
     * @return list<array<string, mixed>>
     */
    private static function adjustments(array $adjustments): array
    {
        return self::sorted(array_map(static fn (Adjustment $item): array => [
            'target' => $item->target->value,
            'line' => $item->lineId,
            'source' => $item->source,
            'promotion' => $item->promotionId,
            'coupon' => $item->couponCode,
            'amount' => self::money($item->amount),
        ], $adjustments));
    }

    /**
     * @param  list<TaxLine>  $taxes
     * @return list<array<string, mixed>>
     */
    private static function taxes(array $taxes): array
    {
        return self::sorted(array_map(static fn (TaxLine $tax): array => [
            'target' => $tax->target->value,
            'line' => $tax->lineId,
            'code' => $tax->code,
            'rate_bp' => $tax->rate->basisPoints,
            'included' => $tax->included,
            'amount' => self::money($tax->amount),
        ], $taxes));
    }

    /**
     * Sort the complete, fixed-field rows bytewise. PHP's regular sort would equate codes like "01" and "1".
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sorted(array $rows): array
    {
        if (count($rows) > 1) {
            $keys = array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows);
            array_multisort($keys, SORT_STRING, $rows);
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function plan(SellingPlan $plan): array
    {
        $delivery = $plan->deliveryPolicy;

        return [
            'id' => $plan->id,
            'billing' => [$plan->billingPolicy, $plan->billingInterval, $plan->billingIntervalCount],
            'cycles' => [$plan->minCycles, $plan->maxCycles],
            'pricing' => self::pricing($plan->pricingPolicy),
            'delivery' => [$delivery->interval, $delivery->intervalCount, $delivery->fulfillAt?->format('U.u'), $delivery->fulfillAfterDays],
            'requires_saved_payment_method' => $plan->requiresSavedPaymentMethod,
            'deposit_rate_bp' => $plan->depositRate?->basisPoints,
            'deposit_fixed' => $plan->depositFixedAmount === null ? null : self::money($plan->depositFixedAmount),
            'balance_due' => [$plan->balanceDueTrigger, $plan->balanceDueDays, $plan->balanceDueAt?->format('U.u')],
        ];
    }

    /** @return array<string, mixed> */
    private static function pricing(PricingPolicy $pricing): array
    {
        return [
            'kind' => $pricing->kind,
            'percentage_off_bp' => $pricing->percentageOff?->basisPoints,
            'fixed_amount' => $pricing->fixedAmount === null ? null : self::money($pricing->fixedAmount),
            'after_cycle' => $pricing->afterCycle,
            'after_cycle_policy' => $pricing->afterCyclePolicy === null ? null : self::pricing($pricing->afterCyclePolicy),
        ];
    }
}
