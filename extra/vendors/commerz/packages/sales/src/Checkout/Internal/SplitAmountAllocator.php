<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Errors\InvalidCommand;
use Commerz\Money\Money;
use Commerz\Money\MoneyAllocator;
use Commerz\Quotes\Data\Adjustment;
use Commerz\Quotes\Data\DeliveryCharge;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Data\QuoteTotals;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SplitAmountAllocator
{
    /**
     * @param  list<list<string>>  $splits
     * @return array<string, QuoteResult> Keyed by the canonical seller reference.
     */
    public function allocate(QuoteResult $quote, array $splits): array
    {
        $groups = $this->partition($quote, $splits);
        $totals = $quote->totals;
        $zero = Money::zero($quote->total->currency);
        $remainingDiscount = $totals->discountTotal;
        $remainingTax = $totals->taxTotal;
        $subtotals = $discounts = $lineTaxes = $excludedTaxes = $weights = $discountCapacity = [];

        foreach ($groups as $seller => $lines) {
            $subtotal = $discount = $tax = $excluded = $zero;
            foreach ($lines as $line) {
                $subtotal = $subtotal->plus($line->subtotal);
                $lineTotal = $line->subtotal;
                foreach ($line->adjustments as $adj) {
                    $discount = $discount->minus($adj->amount);
                    $lineTotal = $lineTotal->plus($adj->amount);
                }
                foreach ($line->taxLines as $item) {
                    $tax = $tax->plus($item->amount);
                    if (! $item->included) {
                        $excluded = $excluded->plus($item->amount);
                        $lineTotal = $lineTotal->plus($item->amount);
                    }
                }
                self::reconcile($lineTotal, $line->total);
            }
            $subtotals[$seller] = $subtotal;
            $discounts[$seller] = $discount;
            $lineTaxes[$seller] = $tax;
            $excludedTaxes[$seller] = $excluded;
            $remainingDiscount = $remainingDiscount->minus($discount);
            $remainingTax = $remainingTax->minus($tax);
            $weights[] = $subtotal->amountMinor;
            $discountCapacity[] = $subtotal->minus($discount)->amountMinor;
        }

        if ($remainingDiscount->isNegative() || $remainingTax->isNegative()) {
            throw new InvalidCommand('cart', 'attributed amounts exceed the quote totals', 'quotes.invalid_totals');
        }

        // A cart of free lines has no price weights. Share any delivery charge equally.
        if ($weights === []) {
            throw self::invalidPartition();
        }
        if (max($weights) === 0) {
            $weights = array_fill(0, count($weights), 1);
        }
        $discountShares = MoneyAllocator::allocate($remainingDiscount, $weights);
        foreach ($discountShares as $i => $share) {
            if ($share->amountMinor > $discountCapacity[$i]) {
                // A line discount may already have exhausted a seller's merchandise value.
                $discountShares = MoneyAllocator::allocate($remainingDiscount, $discountCapacity);
                break;
            }
        }
        $deliveryShares = MoneyAllocator::allocate($totals->deliveryTotal, $weights);

        // Delivery taxes can be included in the charge. Only excluded tax increases the amount payable.
        $unassignedTaxes = MoneyAllocator::allocate($remainingTax, $weights);
        $deliveryTaxes = $deliveryAdjustments = [];
        foreach ($quote->taxLines as $item) {
            if ($item->target !== AdjustmentTarget::Delivery) {
                continue;
            }
            $remainingTax = $remainingTax->minus($item->amount);
            if ($remainingTax->isNegative()) {
                throw new InvalidCommand('cart', 'delivery taxes exceed unattributed tax', 'quotes.invalid_totals');
            }
            if ($item->amount->isZero()) {
                continue;
            }
            // Each delivery tax uses the remaining capacities of the already rounded tax shares.
            $capacities = array_map(static fn (Money $amount): int => $amount->amountMinor, $unassignedTaxes);
            foreach (MoneyAllocator::allocate($item->amount, array_values($capacities)) as $i => $share) {
                $unassignedTaxes[$i] = $unassignedTaxes[$i]->minus($share);
                $deliveryTaxes[$i][] = new TaxLine($item->target, null, $item->code, $item->rate, $share, $item->included);
            }
        }

        foreach ($quote->deliveryAdjustments as $adj) {
            foreach (MoneyAllocator::allocate($adj->amount, $weights) as $i => $share) {
                if (! $share->isZero()) {
                    $deliveryAdjustments[$i][] = Adjustment::delivery($share, $adj->source, $adj->explanation, $adj->promotionId, $adj->couponCode);
                }
            }
        }

        $children = [];
        $sumSubtotal = $sumDiscount = $sumDelivery = $sumTax = $sumTotal = $zero;
        foreach (array_keys($groups) as $i => $seller) {
            $lines = $groups[$seller];
            $subtotal = $subtotals[$seller];
            $discount = $discounts[$seller]->plus($discountShares[$i]);
            $delivery = $deliveryShares[$i];
            $tax = $lineTaxes[$seller]->plus($unassignedTaxes[$i]);
            $excluded = $excludedTaxes[$seller]->plus($unassignedTaxes[$i]);
            foreach ($deliveryTaxes[$i] ?? [] as $item) {
                $tax = $tax->plus($item->amount);
                if (! $item->included) {
                    $excluded = $excluded->plus($item->amount);
                }
            }
            $total = $subtotal->minus($discount)->plus($delivery)->plus($excluded);
            $charge = $quote->delivery;
            $gross = $delivery;
            foreach ($deliveryAdjustments[$i] ?? [] as $adjustment) {
                $gross = $gross->minus($adjustment->amount);
            }

            $orderAdjustments = [];
            $taxLines = [];
            foreach ($lines as $line) {
                foreach ($line->adjustments as $adj) {
                    if ($adj->target === AdjustmentTarget::Order) {
                        $orderAdjustments[] = Adjustment::order($adj->amount, $adj->source, $adj->explanation, $adj->promotionId, $adj->couponCode);
                    }
                }
                array_push($taxLines, ...$line->taxLines);
            }

            $children[$seller] = new QuoteResult(
                $quote->context, $lines, $orderAdjustments,
                $charge === null ? null : new DeliveryCharge($charge->methodCode, $charge->name, $charge->carrier, $gross, $charge->taxIncluded, $charge->mode, $charge->pickupPoint),
                $deliveryAdjustments[$i] ?? [], [...$taxLines, ...$deliveryTaxes[$i] ?? []],
                new QuoteTotals($subtotal, $discount, $delivery, $tax, $total),
                $quote->rejections, $quote->codes, $quote->fingerprint,
            );
            $sumSubtotal = $sumSubtotal->plus($subtotal);
            $sumDiscount = $sumDiscount->plus($discount);
            $sumDelivery = $sumDelivery->plus($delivery);
            $sumTax = $sumTax->plus($tax);
            $sumTotal = $sumTotal->plus($total);
        }
        self::reconcile($sumSubtotal, $totals->subtotal);
        self::reconcile($sumDiscount, $totals->discountTotal);
        self::reconcile($sumDelivery, $totals->deliveryTotal);
        self::reconcile($sumTax, $totals->taxTotal);
        self::reconcile($sumTotal, $quote->total);

        return $children;
    }

    /**
     * @param  list<list<string>>  $splits
     * @return array<string, non-empty-list<QuotedLine>>
     */
    private function partition(QuoteResult $quote, array $splits): array
    {
        $remaining = [];
        foreach ($quote->lines as $line) {
            $remaining[$line->lineId] = $line;
        }
        if (count($remaining) !== count($quote->lines)) {
            throw self::invalidPartition();
        }

        $membership = [];
        foreach ($splits as $index => $ids) {
            if ($ids === []) {
                throw self::invalidPartition();
            }
            foreach ($ids as $id) {
                if (! isset($remaining[$id])) {
                    throw self::invalidPartition();
                }
                unset($remaining[$id]);
                $membership[$id] = $index;
            }
        }
        if ($remaining !== [] || $membership === []) {
            throw self::invalidPartition();
        }

        // Preserve quote line positions even if a splitter returns its ids in another order.
        $groups = $sellerBySplit = $splitBySeller = [];
        foreach ($quote->lines as $line) {
            $index = $membership[$line->lineId];
            $seller = (string) $line->sellable->sellerRef;
            if ($seller === '' || ($sellerBySplit[$index] ?? $seller) !== $seller || ($splitBySeller[$seller] ?? $index) !== $index) {
                throw self::sellerMismatch();
            }
            $sellerBySplit[$index] = $seller;
            $splitBySeller[$seller] = $index;
            $groups[$seller][] = $line;
        }
        ksort($groups, SORT_STRING);

        return $groups;
    }

    private static function reconcile(Money $actual, Money $expected): void
    {
        if ($actual->currency->code !== $expected->currency->code || $actual->amountMinor !== $expected->amountMinor) {
            throw new InvalidCommand('cart', 'allocated amounts do not reconcile to the quote', 'quotes.invalid_totals');
        }
    }

    private static function invalidPartition(): InvalidCommand
    {
        return new InvalidCommand('cart', 'each quoted line must occur exactly once', 'sales.invalid_split_partition');
    }

    private static function sellerMismatch(): InvalidCommand
    {
        return new InvalidCommand('cart', 'each split must identify one distinct seller', 'sales.split_seller_mismatch');
    }
}
