<?php

declare(strict_types=1);

namespace Commerz\Quotes\Data;

use Brick\Math\BigInteger;
use Commerz\Context\CommerceContext;
use Commerz\Errors\InvalidCommand;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Money\MoneyAllocator;
use Commerz\Quotes\Enums\AdjustmentTarget;
use Packman\Attributes\Api;

/**
 * The immutable state passed from stage to stage. The base stage prices the input lines; later stages add
 * adjustments, delivery, taxes and rejections; the totals stage settles it. Any change to amounts after settling
 * drops the totals, so a stage after `totals` cannot leave a result that does not add up.
 */
#[Api(since: '0.1')]
final readonly class QuoteState
{
    /**
     * @param  list<QuoteLine>  $lines  priced lines, in input order (followed by auto-added gift lines)
     * @param  list<Adjustment>  $adjustments
     * @param  list<TaxLine>  $taxLines
     * @param  list<Rejection>  $rejections
     * @param  list<QuotedLine>  $settledLines  set by the totals stage together with `$totals`
     * @param  list<SelectableGiftOffer>  $giftOffers  selectable gift offers unlocked by promotions
     * @param  list<NearMissHint>  $nearMissHints  non-blocking near-miss promotion hints
     */
    private function __construct(
        public QuoteInput $input,
        public array $lines,
        public array $adjustments,
        public array $taxLines,
        public ?DeliveryCharge $delivery,
        public array $rejections,
        public array $settledLines,
        public ?QuoteTotals $totals,
        public array $giftOffers = [],
        public array $nearMissHints = [],
    ) {
        /** @var array<string, int> $positions */
        $positions = [];

        foreach ($lines as $index => $line) {
            $key = self::lineKey($line->lineId);

            // First match wins, matching the previous array_find scan.
            if (! array_key_exists($key, $positions)) {
                $positions[$key] = $index;
            }
        }

        /** @var array<string, int> $lineSums */
        $lineSums = [];
        /** @var array<string, true> $lineOverflow */
        $lineOverflow = [];
        $deliverySum = 0;
        $deliveryOverflow = false;

        foreach ($adjustments as $adjustment) {
            if ($adjustment->target === AdjustmentTarget::Line && $adjustment->lineId !== null) {
                $key = self::lineKey($adjustment->lineId);

                if (isset($lineOverflow[$key])) {
                    continue;
                }

                $sum = self::fitMinor($lineSums[$key] ?? 0, $adjustment->amount->amountMinor);

                if ($sum === null) {
                    unset($lineSums[$key]);
                    $lineOverflow[$key] = true;
                } else {
                    $lineSums[$key] = $sum;
                }
            } elseif ($adjustment->target === AdjustmentTarget::Delivery && ! $deliveryOverflow) {
                $sum = self::fitMinor($deliverySum, $adjustment->amount->amountMinor);

                if ($sum === null) {
                    $deliveryOverflow = true;
                } else {
                    $deliverySum = $sum;
                }
            }
        }

        $itemsNet = 0;
        $itemsNetKnown = $lineOverflow === [];

        if ($itemsNetKnown) {
            foreach ($lines as $line) {
                $net = self::fitMinor($line->subtotal()->amountMinor, $lineSums[self::lineKey($line->lineId)] ?? 0);
                $next = $net === null ? null : self::fitMinor($itemsNet, $net);

                if ($next === null) {
                    $itemsNetKnown = false;
                    break;
                }

                $itemsNet = $next;
            }
        }

        $this->linePositions = $positions;
        $this->lineAdjustmentSums = $lineSums;
        $this->lineAdjustmentOverflow = $lineOverflow;
        $this->deliveryAdjustmentMinor = $deliverySum;
        $this->deliveryAdjustmentOverflow = $deliveryOverflow;
        $this->itemsNetMinor = $itemsNetKnown ? $itemsNet : null;
    }

    /**
     * Line ids such as "1" are prefixed so PHP does not cast them to int keys.
     *
     * @var array<string, int>
     */
    private array $linePositions;

    /**
     * Sum of line-adjustment minor units when that sum fits in int64.
     *
     * @var array<string, int>
     */
    private array $lineAdjustmentSums;

    /** @var array<string, true> lines whose adjustment minor sum does not fit in int64 */
    private array $lineAdjustmentOverflow;

    private int $deliveryAdjustmentMinor;

    private bool $deliveryAdjustmentOverflow;

    /** @var int|null items net when every line net fits in int64; null defers overflow to the read */
    private ?int $itemsNetMinor;

    private static function lineKey(string $lineId): string
    {
        return "\0".$lineId;
    }

    /** Sum of two minor units, or null when the result does not fit int64. */
    private static function fitMinor(int $left, int $right): ?int
    {
        $sum = BigInteger::of($left)->plus($right);

        if ($sum->isLessThan(PHP_INT_MIN) || $sum->isGreaterThan(PHP_INT_MAX)) {
            return null;
        }

        return $sum->toInt();
    }

    public static function start(QuoteInput $input): self
    {
        return new self($input, [], [], [], null, [], [], null, [], []);
    }

    /** Replaces the quote input before lines are priced (used by Stage 01 `cart_transform`). */
    public function withInput(QuoteInput $input): self
    {
        if ($this->lines !== []) {
            throw new InvalidCommand('input', 'cannot replace quote input after lines have been priced', 'quotes.already_priced');
        }

        if (! $input->context->currency->equals($this->currency())) {
            throw new InvalidCommand('currency', 'transformed input must preserve the quote currency', 'quotes.currency_mismatch');
        }

        return new self($input, [], [], [], null, $this->rejections, [], null);
    }

    public function context(): CommerceContext
    {
        return $this->input->context;
    }

    public function currency(): Currency
    {
        return $this->input->context->currency;
    }

    public function line(string $lineId): ?QuoteLine
    {
        $index = $this->linePositions[self::lineKey($lineId)] ?? null;

        return $index === null ? null : $this->lines[$index];
    }

    /** The line's subtotal after its own line adjustments: the base for later line discounts and allocation. */
    public function lineNet(string $lineId): Money
    {
        $line = $this->line($lineId) ?? throw new InvalidCommand('lineId', "'{$lineId}' is not a priced line", 'quotes.unknown_line');
        $key = self::lineKey($lineId);

        if (isset($this->lineAdjustmentOverflow[$key])) {
            $net = $line->subtotal();

            foreach ($this->adjustments as $adjustment) {
                if ($adjustment->target === AdjustmentTarget::Line && $adjustment->lineId === $lineId) {
                    $net = $net->plus($adjustment->amount);
                }
            }

            return $net;
        }

        $extra = $this->lineAdjustmentSums[$key] ?? 0;

        return $extra === 0 ? $line->subtotal() : $line->subtotal()->plus(Money::ofMinor($extra, $line->unitPrice->currency));
    }

    /** Sum of all line nets, before order-level adjustments. */
    public function itemsNet(): Money
    {
        if ($this->itemsNetMinor !== null) {
            return Money::ofMinor($this->itemsNetMinor, $this->currency());
        }

        $total = Money::zero($this->currency());

        foreach ($this->lines as $line) {
            $total = $total->plus($this->lineNet($line->lineId));
        }

        return $total;
    }

    /**
     * Shares of every order-level adjustment carried by the lines, in adjustment order then line order: each one is
     * spread by MoneyAllocator over what is left of each line (its net after line adjustments and earlier shares), so
     * no line goes below zero and the shares add up exactly. The same split the totals stage settles, so a tax computed
     * on it matches the settled lines to the minor unit.
     *
     * @return list<Adjustment> allocated shares (target Order, lineId set); zero shares are omitted
     *
     * @throws InvalidCommand quotes.negative_total when order-level adjustments exceed the items total
     */
    public function allocatedOrderAdjustments(): array
    {
        // Line ids such as '1' become integer array keys, so ids and amounts are kept as parallel lists.
        $ids = [];
        $remaining = [];

        foreach ($this->lines as $line) {
            $ids[] = $line->lineId;
            $remaining[] = $this->lineNet($line->lineId)->amountMinor;
        }

        $allocated = [];

        foreach ($this->adjustments as $adjustment) {
            if ($adjustment->target !== AdjustmentTarget::Order) {
                continue;
            }

            if (array_sum($remaining) + $adjustment->amount->amountMinor < 0) {
                throw new InvalidCommand('adjustments', 'order-level adjustments exceed the items total', 'quotes.negative_total');
            }

            foreach (MoneyAllocator::allocate($adjustment->amount, array_values($remaining)) as $index => $share) {
                if ($share->isZero()) {
                    continue;
                }

                $allocated[] = $adjustment->allocatedTo($ids[$index], $share);
                $remaining[$index] += $share->amountMinor;
            }
        }

        return $allocated;
    }

    /** Delivery price after delivery adjustments, or null without a delivery charge. */
    public function deliveryNet(): ?Money
    {
        if ($this->delivery === null) {
            return null;
        }

        $net = $this->delivery->price;

        if ($this->deliveryAdjustmentOverflow) {
            foreach ($this->adjustments as $adjustment) {
                if ($adjustment->target === AdjustmentTarget::Delivery) {
                    $net = $net->plus($adjustment->amount);
                }
            }

            return $net;
        }

        return $this->deliveryAdjustmentMinor === 0
            ? $net
            : $net->plus(Money::ofMinor($this->deliveryAdjustmentMinor, $net->currency));
    }

    /** Adds the line, or replaces the line with the same id. The id must come from the input. */
    public function withLine(QuoteLine $line): self
    {
        if ($this->input->line($line->lineId) === null) {
            throw new InvalidCommand('lineId', "'{$line->lineId}' is not an input line", 'quotes.unknown_line');
        }

        $this->assertCurrency($line->unitPrice, 'unitPrice');
        $lines = $this->lines;
        $index = $this->linePositions[self::lineKey($line->lineId)] ?? null;

        if ($index === null) {
            $lines[] = $line;
        } else {
            $lines[$index] = $line;
        }

        return $this->changed(lines: array_values($lines));
    }

    public function withAdjustment(Adjustment $adjustment): self
    {
        $this->assertCurrency($adjustment->amount, 'amount');

        if ($adjustment->lineId !== null && $this->line($adjustment->lineId) === null) {
            throw new InvalidCommand('lineId', "'{$adjustment->lineId}' is not a priced line", 'quotes.unknown_line');
        }

        return $this->changed(adjustments: [...$this->adjustments, $adjustment]);
    }

    public function withDelivery(?DeliveryCharge $delivery): self
    {
        if ($delivery !== null) {
            $this->assertCurrency($delivery->price, 'price');
        }

        return $this->changed(delivery: $delivery, clearDelivery: $delivery === null);
    }

    public function withTaxLine(TaxLine $tax): self
    {
        $this->assertCurrency($tax->amount, 'amount');

        if ($tax->lineId !== null && $this->line($tax->lineId) === null) {
            throw new InvalidCommand('lineId', "'{$tax->lineId}' is not a priced line", 'quotes.unknown_line');
        }

        return $this->changed(taxLines: [...$this->taxLines, $tax]);
    }

    /** Adds an auto-added free gift line (not from input). Must be marked `$isGift = true` with zero unit price. */
    public function withGiftLine(QuoteLine $line): self
    {
        if (! $line->isGift) {
            throw new InvalidCommand('line', 'gift lines must have isGift set to true', 'quotes.invalid_line');
        }

        if (! $line->unitPrice->isZero()) {
            throw new InvalidCommand('unitPrice', 'gift line unit price must be zero', 'quotes.invalid_line');
        }

        if ($this->input->line($line->lineId) !== null) {
            throw new InvalidCommand('lineId', "gift line id '{$line->lineId}' collides with an input line", 'quotes.invalid_line');
        }

        $this->assertCurrency($line->unitPrice, 'unitPrice');
        $lines = $this->lines;
        $index = $this->linePositions[self::lineKey($line->lineId)] ?? null;

        if ($index === null) {
            $lines[] = $line;
        } else {
            $lines[$index] = $line;
        }

        return $this->changed(lines: array_values($lines));
    }

    /** Records a selectable gift offer without changing amounts. */
    public function withGiftOffer(SelectableGiftOffer $offer): self
    {
        return new self(
            $this->input,
            $this->lines,
            $this->adjustments,
            $this->taxLines,
            $this->delivery,
            $this->rejections,
            $this->settledLines,
            $this->totals,
            [...$this->giftOffers, $offer],
            $this->nearMissHints,
        );
    }

    /** Records a near-miss promotion hint without changing amounts, so it keeps settled totals. */
    public function withNearMissHint(NearMissHint $hint): self
    {
        if ($hint->missingAmount !== null) {
            $this->assertCurrency($hint->missingAmount, 'missingAmount');
        }

        if ($hint->thresholdAmount !== null) {
            $this->assertCurrency($hint->thresholdAmount, 'thresholdAmount');
        }

        return new self(
            $this->input,
            $this->lines,
            $this->adjustments,
            $this->taxLines,
            $this->delivery,
            $this->rejections,
            $this->settledLines,
            $this->totals,
            $this->giftOffers,
            [...$this->nearMissHints, $hint],
        );
    }

    /** Recording a rejection does not change amounts, so it keeps settled totals. */
    public function withRejection(Rejection $rejection): self
    {
        return new self(
            $this->input,
            $this->lines,
            $this->adjustments,
            $this->taxLines,
            $this->delivery,
            [...$this->rejections, $rejection],
            $this->settledLines,
            $this->totals,
            $this->giftOffers,
            $this->nearMissHints,
        );
    }

    /**
     * Settles the quote; called by the totals stage.
     *
     * @param  list<QuotedLine>  $lines
     */
    public function withTotals(array $lines, QuoteTotals $totals): self
    {
        return new self(
            $this->input,
            $this->lines,
            $this->adjustments,
            $this->taxLines,
            $this->delivery,
            $this->rejections,
            $lines,
            $totals,
            $this->giftOffers,
            $this->nearMissHints,
        );
    }

    /**
     * @param  list<QuoteLine>|null  $lines
     * @param  list<Adjustment>|null  $adjustments
     * @param  list<TaxLine>|null  $taxLines
     */
    private function changed(
        ?array $lines = null,
        ?array $adjustments = null,
        ?array $taxLines = null,
        ?DeliveryCharge $delivery = null,
        bool $clearDelivery = false,
    ): self {
        return new self(
            $this->input,
            $lines ?? $this->lines,
            $adjustments ?? $this->adjustments,
            $taxLines ?? $this->taxLines,
            $clearDelivery ? null : ($delivery ?? $this->delivery),
            $this->rejections,
            [],
            null,
            $this->giftOffers,
            $this->nearMissHints,
        );
    }

    private function assertCurrency(Money $amount, string $field): void
    {
        if (! $amount->currency->equals($this->currency())) {
            throw new InvalidCommand($field, "{$amount->currency->code} differs from the quote currency {$this->currency()->code}", 'quotes.currency_mismatch');
        }
    }
}
