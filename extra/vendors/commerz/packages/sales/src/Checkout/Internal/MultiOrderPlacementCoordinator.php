<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Identity\Uuid7;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Operations\Contracts\CommittedEvents;
use Commerz\Outbox\Contracts\Outbox;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Ports\Promotions\Contracts\PromotionUsage;
use Commerz\Ports\Promotions\Data\ConsumePromotionUsage;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Stock\Data\ReserveLine;
use Commerz\Ports\Stock\Data\ReserveStock;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartKind;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;
use Commerz\Sales\Checkout\Data\CheckoutGroupAllocationView;
use Commerz\Sales\Checkout\Data\PlacedOrderGroup;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Common\Internal\OrderJournal;
use Commerz\Sales\Common\Internal\OrderRows;
use Commerz\Sales\Common\Internal\OrderWriter;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Numbering\Data\OrderNumbering;
use Commerz\Sales\Numbering\Exceptions\InvalidOrderNumber;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Sales\Orders\Enums\OrderState;
use Commerz\Sales\Orders\Events\OrderPlaced;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Commerz\Time\PgTimestamp;
use DateTimeImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use LogicException;
use Packman\Attributes\Internal;

/** Writes a placement under the cart lock, in the same transaction as the receipt. */
#[Internal]
final readonly class MultiOrderPlacementCoordinator
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private TableNames $tables,
        private OrderSplitterPort $splitter,
        private SplitAmountAllocator $allocator,
        private SalesOptions $config,
        private OrderWriter $writer,
        private OrderRows $orders,
        private StockReservations $stock,
        private PromotionUsage $usage,
        private OrderJournal $journal,
        private Outbox $outbox,
        private CommittedEvents $events,
    ) {}

    public function placeSingle(PlaceOrder $command, Placement $placement): OrderView
    {
        return $this->placeSingleWithEvent($command, $placement)['order'];
    }

    /** @return array{order: OrderView, eventId: string} */
    public function placeSingleWithEvent(PlaceOrder $command, Placement $placement): array
    {
        if (count($this->splitter->split($placement->quote)) > 1) {
            throw new InvalidCommand('cart', 'use placeGroup() for multiple sellers', 'sales.multi_seller_split_unsupported');
        }
        $id = OrderId::generate();
        $this->claim($placement, $id->value, null);
        $number = $this->number($placement, $id);
        $this->writer->insert($id, $number, $placement->channel, $placement->cart, $placement->quote,
            $placement->customer, $command->actor, $placement->at, $this->dueAt($placement));

        $this->reserve($id, $placement, $placement->quote);
        $this->consumePromotions($placement, 'order:'.$id->value);
        $eventId = $this->announce($id, $number, $command, $placement, $placement->quote);

        return ['order' => $this->orders->get($id->value), 'eventId' => $eventId];
    }

    public function placeGrouped(PlaceOrder $command, Placement $placement): PlacedOrderGroup
    {
        $splits = $this->splitter->split($placement->quote);
        if (count($splits) > 1 && ! $this->config->multiOrderSplit) {
            throw new InvalidCommand('cart', 'multi-seller checkout is disabled', 'sales.multi_seller_split_unsupported');
        }
        $quotes = $this->allocator->allocate($placement->quote, $splits);
        $group = Uuid7::generate();
        $now = PgTimestamp::format($placement->at);
        $cart = $placement->cart;
        $totals = $placement->quote->totals;
        $this->claim($placement, null, $group);
        $this->table('order_groups')->insert([
            'id' => $group, 'cart_id' => $cart->id, 'store_id' => $placement->store->id->value,
            'channel_id' => $cart->channel->value, 'customer_ref' => $cart->customer === null ? null : (string) $cart->customer,
            'currency' => $cart->currency->code, 'subtotal_minor' => $totals->subtotal->amountMinor,
            'discount_total_minor' => $totals->discountTotal->amountMinor, 'delivery_total_minor' => $totals->deliveryTotal->amountMinor,
            'tax_total_minor' => $totals->taxTotal->amountMinor, 'total_minor' => $totals->total->amountMinor,
            'quote_fingerprint' => $placement->quote->fingerprint, 'status' => 'placed',
            'placed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $allocations = $ids = [];
        foreach ($quotes as $seller => $quote) {
            $id = OrderId::generate();
            $number = $this->number($placement, $id);
            $this->insertChild($group, $seller, $id, $number, $placement, $command, $quote);
            $this->reserve($id, $placement, $quote);
            $this->announce($id, $number, $command, $placement, $quote);
            $ids[] = $id->value;
            $allocations[] = [
                'id' => Uuid7::generate(), 'order_group_id' => $group, 'order_id' => $id->value,
                'seller_ref' => $seller, 'currency' => $cart->currency->code,
                'subtotal_minor' => $quote->totals->subtotal->amountMinor, 'discount_minor' => $quote->totals->discountTotal->amountMinor,
                'delivery_minor' => $quote->totals->deliveryTotal->amountMinor, 'tax_minor' => $quote->totals->taxTotal->amountMinor,
                'total_minor' => $quote->total->amountMinor, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        $this->table('order_group_allocations')->insert($allocations);
        $this->consumePromotions($placement, 'checkout_group:'.$group);

        return $this->restore(['order_group_id' => $group, 'order_ids' => $ids]);
    }

    private function claim(Placement $placement, ?string $orderId, ?string $groupId): void
    {
        $cart = $placement->cart->id;
        $inserted = $this->table('cart_placements')->insertOrIgnore([
            'cart_id' => $cart, 'mode' => $orderId === null ? 'group' : 'single',
            'order_id' => $orderId, 'order_group_id' => $groupId, 'created_at' => PgTimestamp::format($placement->at),
        ]);
        if ($inserted === 0) {
            throw new CartAlreadyPlaced($cart, $this->placedOrderId($cart));
        }
    }

    public function placedOrderId(string $cart): ?string
    {
        $id = $this->table('cart_placements')->where('cart_id', $cart)->value('order_id');

        return is_string($id) ? $id : null;
    }

    /** @param array<array-key, mixed> $receipt */
    public function restore(array $receipt): PlacedOrderGroup
    {
        $id = $receipt['order_group_id'] ?? null;
        $ids = $receipt['order_ids'] ?? null;
        if (! is_string($id) || ! is_array($ids) || $ids === []) {
            throw new LogicException('Invalid grouped placement receipt.');
        }

        $group = $this->table('order_groups')->where('id', $id)->first() ?? throw new LogicException('Missing checkout group.');
        $currency = Currency::of(Rows::string($group, 'currency'));
        $rows = $this->table('orders')->where('order_group_id', $id)->get()->keyBy('id');
        $stored = $this->table('order_group_allocations')->where('order_group_id', $id)->get()->keyBy('order_id');
        $children = $allocations = [];
        foreach ($ids as $orderId) {
            if (! is_string($orderId)) {
                throw new LogicException('Invalid order id in grouped receipt.');
            }
            $children[] = $rows->get($orderId) ?? throw new LogicException('Missing child order.');
            $row = $stored->get($orderId) ?? throw new LogicException('Missing checkout allocation.');
            $money = static fn (string $key): Money => new Money(Rows::int($row, $key.'_minor'), $currency);
            $allocations[] = new CheckoutGroupAllocationView(
                new OrderId($orderId), SellerRef::fromString(Rows::string($row, 'seller_ref')),
                $money('subtotal'), $money('discount'), $money('delivery'), $money('tax'), $money('total'),
                $money('captured'), $money('refunded'), OrderState::from(Rows::string($row, 'status')),
            );
        }
        $orders = $this->orders->hydrate($children);
        if ($orders === []) {
            throw new LogicException('Empty checkout group.');
        }

        return new PlacedOrderGroup($id, new CartId(Rows::string($group, 'cart_id')), $currency,
            new Money(Rows::int($group, 'total_minor'), $currency), $orders, $allocations);
    }

    private function table(string $name): Builder
    {
        return $this->connections->connection($this->tables->connection())->table($this->tables->table($name));
    }

    private function dueAt(Placement $placement): ?DateTimeImmutable
    {
        $minutes = $this->config->paymentDueMinutes;

        return $placement->cart->kind === CartKind::Cart && $minutes !== null ? $placement->at->modify("+{$minutes} minutes") : null;
    }

    private function reserve(OrderId $id, Placement $placement, QuoteResult $quote): void
    {
        $lines = self::reserveLines($quote);
        if ($lines !== []) {
            $this->stock->reserve(new ReserveStock('order:'.$id->value, $placement->channel->id, $lines));
        }
    }

    private function consumePromotions(Placement $placement, string $ref): void
    {
        if ($placement->applied !== []) {
            $this->usage->consume(new ConsumePromotionUsage($ref, $placement->cart->customer, $placement->applied));
        }
    }

    private function announce(OrderId $id, string $number, PlaceOrder $command, Placement $placement, QuoteResult $quote): string
    {
        $cart = $placement->cart;
        $total = $quote->total;
        $this->journal->append($id, 'placed', $command->actor, [
            'number' => $number,
            'total_minor' => $total->amountMinor,
            'currency' => $total->currency->code,
        ]);
        $event = IntegrationEvent::of('sales.order_placed', 'order:'.$id->value, [
            'order_id' => $id->value,
            'number' => $number,
            'channel_id' => $placement->channel->id->value,
            'customer_ref' => $cart->customer === null ? null : (string) $cart->customer,
            'total_minor' => $total->amountMinor,
            'currency' => $total->currency->code,
        ]);
        $this->outbox->record($event);
        $this->events->dispatch(new OrderPlaced($id, $number));

        return $event->eventId;
    }

    /** The number is drawn inside the transaction (D34) and checked before it reaches the table. @throws InvalidOrderNumber */
    private function number(Placement $placement, OrderId $id): string
    {
        $number = $placement->generator->next(new OrderNumbering($placement->store, $placement->channel->id, $id, $placement->at));

        if (preg_match('/\A(?=[A-Za-z0-9-]{1,64}\z)[A-Za-z0-9-]*[A-Za-z0-9]/', $number) !== 1) {
            throw new InvalidOrderNumber($placement->generator->key(), $number);
        }

        return $number;
    }

    /**
     * The physical lines only, one per sellable: services and digital goods hold no stock.
     *
     * @return list<ReserveLine>
     */
    private static function reserveLines(QuoteResult $quote): array
    {
        $quantities = [];
        $sellables = [];

        foreach ($quote->lines as $line) {
            if ($line->sellable->kind !== SellableKind::Physical) {
                continue;
            }

            $key = (string) $line->sellable->ref;
            $quantities[$key] = ($quantities[$key] ?? 0) + $line->quantity;
            $sellables[$key] = $line->sellable->ref;
        }

        return array_map(
            static fn (SellableRef $sellable, int $quantity): ReserveLine => new ReserveLine($sellable, $quantity),
            $sellables,
            $quantities,
        );
    }

    /**
     * OrderWriter owns both snapshot inserts. Supply the two grouped column defaults only
     * while it writes this child. An exception unwinds the enclosing placement savepoint.
     */
    private function insertChild(string $group, string $seller, OrderId $id, string $number, Placement $placement, PlaceOrder $command, QuoteResult $quote): void
    {
        $db = $this->connections->connection($this->tables->connection());
        $key = 'commerz.checkout_child';
        $previous = $db->scalar('select current_setting(?, true)', [$key], useReadPdo: false);
        $context = json_encode(['group' => $group, 'seller' => $seller], JSON_THROW_ON_ERROR);
        $db->selectOne('select set_config(?, ?, true)', [$key, $context], useReadPdo: false);
        $this->writer->insert($id, $number, $placement->channel, $placement->cart, $quote,
            $placement->customer, $command->actor, $placement->at, $this->dueAt($placement));
        $db->selectOne('select set_config(?, ?, true)', [$key, $previous ?? ''], useReadPdo: false);
    }
}
