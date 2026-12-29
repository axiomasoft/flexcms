<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Operations\Fingerprint;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\CartNotFound;
use Commerz\Sales\Carts\Exceptions\SellableNotPurchasable;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\AcceptedQuoteDigest;
use Commerz\Sales\Checkout\Data\PlacedOrderGroup;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Checkout\Exceptions\CartEmpty;
use Commerz\Sales\Checkout\Exceptions\DeliveryRequired;
use Commerz\Sales\Checkout\Exceptions\QuoteChanged;
use Commerz\Sales\Checkout\Exceptions\QuoteCompositionChanged;
use Commerz\Sales\Common\Internal\CartQuoter;
use Commerz\Sales\Common\Internal\CartRow;
use Commerz\Sales\Common\Internal\CartRows;
use Commerz\Sales\Common\Internal\OrderRows;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Numbering\Contracts\OrderNumberGenerator;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Contributions\Contributions;

/**
 * The placement protocol of knowledge/sales-design#placement. Everything that reads — the quote, the channel, the
 * store, the customer, the number generator — runs before the transaction; inside it, in the global lock order:
 * receipt → cart `for update` → order snapshot with its number → stock (reserve) → promotion usage (consume) →
 * conversion of the cart, journal, outbox. A failure of any step rolls all of them back (EXT-01).
 */
#[Internal]
final readonly class OrderPlacement implements Checkout
{
    private const string SCOPE = 'sales.place_order';

    public function __construct(
        private Transactions $transactions,
        private OperationReceipts $receipts,
        private Contributions $contributions,
        private Channels $channels,
        private Stores $stores,
        private CustomerDirectory $customers,
        private CartRows $carts,
        private CartQuoter $quoter,
        private SalesOptions $config,
        private OrderRows $orders,
        private MultiOrderPlacementCoordinator $coordinator,
        private ?SaleTermsGuard $termsGuard = null,
    ) {}

    public function place(PlaceOrder $command): OrderView
    {
        return $this->checkout($command, self::SCOPE,
            $this->coordinator->placeSingle(...),
            static fn (OrderView $order): array => ['order_id' => $order->id->value],
            fn (array $stored): OrderView => $this->orders->get(self::storedOrderId($stored)),
        );
    }

    public function placeGroup(PlaceOrder $command): PlacedOrderGroup
    {
        return $this->checkout($command, 'sales.place_group',
            $this->coordinator->placeGrouped(...),
            static fn (PlacedOrderGroup $group): array => [
                'order_group_id' => $group->groupId,
                'order_ids' => array_map(static fn (OrderView $order): string => $order->id->value, $group->orders),
            ],
            $this->coordinator->restore(...),
        );
    }

    /**
     * @template T of OrderView|PlacedOrderGroup
     *
     * @param  callable(PlaceOrder, Placement): T  $place
     * @param  callable(T): array<array-key, mixed>  $encode
     * @param  callable(array<array-key, mixed>): T  $decode
     * @return T
     */
    private function checkout(PlaceOrder $command, string $scope, callable $place, callable $encode, callable $decode): OrderView|PlacedOrderGroup
    {
        $prepared = $this->carts->find($command->cart->value) ?? throw new CartNotFound($command->cart->value);
        $placement = $prepared->state === CartState::Converted ? null : $this->prepare($command, $prepared);

        $work = function () use ($prepared, $placement, $place, $command): OrderView|PlacedOrderGroup {
            $this->termsGuard?->shared();
            $cart = $this->carts->lock($prepared->id);
            if ($cart->state === CartState::Converted || $placement === null) {
                throw new CartAlreadyPlaced($cart->id, $this->coordinator->placedOrderId($cart->id));
            }
            if ($cart->version !== $prepared->version) {
                throw new CartChanged($cart->id, $prepared->version, $cart->version);
            }
            if ($command->expectedQuoteDigest === null && $cart->lastQuotedVersion !== null && $cart->lastQuotedVersion !== $cart->version) {
                throw new CartChanged($cart->id, $cart->lastQuotedVersion, $cart->version);
            }

            $at = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $freshQuote = $this->quoter->quoteCart($cart, $at)->quote;
            $this->assertQuoteAcceptable($command, $cart, $freshQuote);

            if ($command->expectedQuoteDigest !== null) {
                if (AcceptedQuoteDigest::fromQuote($freshQuote)->value() !== $command->expectedQuoteDigest->value()) {
                    throw new QuoteCompositionChanged;
                }
            } elseif ($cart->lastQuotedTermsHash !== null && $cart->lastQuotedTermsHash !== TermsV1::hashForQuote($cart, $freshQuote)) {
                throw new QuoteChanged($command->expectedTotal, $freshQuote->total);
            }

            $freshPlacement = new Placement(
                $cart,
                $freshQuote,
                $freshQuote->appliedPromotions(),
                $placement->channel,
                $placement->store,
                $placement->customer,
                $placement->generator,
                $at,
            );

            $result = $place($command, $freshPlacement);
            $this->carts->convert($cart);

            return $result;
        };

        return $this->transactions->run(function () use ($command, $prepared, $scope, $work, $encode, $decode): OrderView|PlacedOrderGroup {
            if ($command->idempotencyKey === null) {
                return $work();
            }

            $request = [
                'cart' => $prepared->id,
                'version' => $prepared->version,
                'expected_total' => [$command->expectedTotal->amountMinor, $command->expectedTotal->currency->code],
            ];
            if ($command->expectedQuoteDigest !== null) {
                $request['expected_quote_digest'] = $command->expectedQuoteDigest->value();
            }

            return $this->receipts->once($scope, $command->idempotencyKey, Fingerprint::of($request), $work, $encode, $decode);
        }, lockTimeoutMs: 3000);
    }

    /**
     * Steps 1–3: everything that only reads, so that no port is called under the locks of the transaction.
     *
     * @throws CartEmpty|SellableNotPurchasable|ShippingAddressRequired|DeliveryRequired|QuoteChanged
     */
    private function prepare(PlaceOrder $command, CartRow $cart): Placement
    {
        if ($cart->lines === []) {
            throw new CartEmpty($cart->id);
        }

        $at = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // The same calculation as `Carts::quote`, so the total the buyer accepted is the total checked here.
        $quote = $this->quoter->quoteCart($cart, $at)->quote;
        $this->assertQuoteAcceptable($command, $cart, $quote);

        $channel = $this->channels->assertActive($cart->channel, $cart->currency);

        return new Placement(
            $cart,
            $quote,
            $quote->appliedPromotions(),
            $channel,
            $this->stores->find($channel->store),
            $cart->customer === null ? null : $this->customers->find($cart->customer),
            $this->contributions->get(OrderNumberGenerator::KIND, $this->config->numberGenerator, OrderNumberGenerator::class),
            $at,
        );
    }

    /** @throws SellableNotPurchasable|ShippingAddressRequired|DeliveryRequired|QuoteChanged */
    private function assertQuoteAcceptable(PlaceOrder $command, CartRow $cart, QuoteResult $quote): void
    {
        $ships = false;

        foreach ($quote->lines as $line) {
            if (! $line->sellable->purchasable) {
                throw new SellableNotPurchasable($line->sellable->ref, $line->sellable->unavailableReason); // CTX-01
            }

            $ships = $ships || $line->sellable->requiresShipping;
        }

        $confirmedPickup = $quote->delivery !== null
            && $quote->delivery->mode !== null
            && $quote->delivery->mode->requiresPickupPoint()
            && $quote->delivery->pickupPoint !== null;

        if ($ships && ! $confirmedPickup && $cart->shippingAddress === null) {
            throw new ShippingAddressRequired;
        }

        if ($ships && $this->config->requireDelivery && $quote->delivery === null) {
            throw new DeliveryRequired($cart->id);
        }

        if (! $command->expectedTotal->equals($quote->total)) {
            throw new QuoteChanged($command->expectedTotal, $quote->total);
        }
    }

    /** @param  array<array-key, mixed>  $stored */
    private static function storedOrderId(array $stored): string
    {
        $id = $stored['order_id'] ?? null;

        return is_string($id) ? $id : throw new LogicException('The receipt of a placement holds no order id.');
    }
}
