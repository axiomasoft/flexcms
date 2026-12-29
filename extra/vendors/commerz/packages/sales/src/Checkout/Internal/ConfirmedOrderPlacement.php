<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Errors\CommerzException;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Contracts\SaleTermsGuard;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Operations\Fingerprint;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Delivery\Contracts\CheckedPickup;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\SelectedPickup;
use Commerz\Ports\Stock\Exceptions\InsufficientStock;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Quotes\Exceptions\QuoteFailed;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\SellableNotPurchasable;
use Commerz\Sales\Carts\Exceptions\ShippingAddressRequired;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\AcceptedOffer;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\OfferView;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Checkout\Exceptions\CartAlreadyPlaced;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Checkout\Exceptions\CartEmpty;
use Commerz\Sales\Checkout\Exceptions\DeliveryRequired;
use Commerz\Sales\Common\Internal\CartQuoter;
use Commerz\Sales\Common\Internal\CartRow;
use Commerz\Sales\Common\Internal\CartRows;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Numbering\Contracts\OrderNumberGenerator;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Commerz\Time\Contracts\Clock;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Contributions\Contributions;

/**
 * Confirmed checkout protocol (C7 / T14): quote snapshots canonical `terms.v1` + private `execution_refs`,
 * confirm verifies all four hashes + execution_refs + version + window inside a PostgreSQL transaction
 * under `SaleTermsGuard::shared()` before reserving stock and placing the order.
 */
#[Internal]
final readonly class ConfirmedOrderPlacement implements ConfirmedCheckout
{
    public const string CONFIRM_SCOPE = 'sales.confirm_offer.v1';

    private const string RECEIPT_SCHEMA = 'confirm_offer_receipt.v1';

    public function __construct(
        private Transactions $transactions,
        private SaleTermsGuard $termsGuard,
        private OperationReceipts $receipts,
        private Contributions $contributions,
        private Channels $channels,
        private Stores $stores,
        private CustomerDirectory $customers,
        private CartRows $carts,
        private CartQuoter $quoter,
        private SalesOptions $config,
        private MultiOrderPlacementCoordinator $coordinator,
        private CheckoutOffers $offers,
        private Clock $clock,
        private ?CheckedPickup $checkedPickup = null,
    ) {}

    public function quote(QuoteOffer $query): OfferView
    {
        return $this->transactions->run(function () use ($query): OfferView {
            $this->termsGuard->shared();
            $cart = CartRows::assertOpen($this->carts->get($query->cart->value));

            if ($cart->version !== $query->expectedVersion) {
                throw new CartChanged($cart->id, $query->expectedVersion, $cart->version);
            }

            if ($cart->lines === []) {
                throw new CartEmpty($cart->id);
            }

            $issuedAt = $this->now();
            $expiresAt = $issuedAt->modify("+{$query->ttlSeconds} seconds");
            $channel = $this->channels->assertActive($cart->channel, $cart->currency);
            $store = $this->stores->find($channel->store);

            $quoted = $this->quoter->quoteCart($cart, $issuedAt);
            $quote = $quoted->quote;
            $this->assertQuoteValid($cart, $quote);

            $selectedPickup = $this->resolvePickup($cart, $quote, $issuedAt);

            $terms = TermsV1::fromQuote(
                $cart,
                $quote,
                $channel,
                $store,
                $selectedPickup,
                $query->testMode,
                $query->aliases,
                $query->saleTermsVersion,
                $query->rulesVersion,
            );
            $termsHash = Fingerprint::of($terms);
            $executionRefs = TermsV1::executionRefs($store, $channel, $quote, $selectedPickup, $query->sellerRef);

            $offer = $this->offers->issue(
                $cart->id,
                $cart->version,
                $query->scopeRef,
                $query->subjectRef,
                TermsV1::VERSION,
                $terms,
                $termsHash,
                $executionRefs,
                $quote->total,
                $issuedAt,
                $expiresAt,
            );

            return new OfferView(
                $offer->offerId,
                new CartId($offer->cartId),
                $offer->cartVersion,
                $offer->termsVersion,
                $offer->terms,
                $offer->termsHash,
                $offer->total,
                $offer->issuedAt,
                $offer->expiresAt,
            );
        });
    }

    public function confirm(ConfirmOffer $input): PlacementReceipt
    {
        $fingerprint = Fingerprint::of([
            'op' => self::CONFIRM_SCOPE,
            'scope_ref' => $input->scopeRef,
            'subject_ref' => $input->subjectRef,
            'test_mode' => $input->testMode,
            'cart' => $input->cart->value,
            'offer_id' => $input->offerId,
            'cart_version' => $input->cartVersion,
            'terms_hash' => $input->termsHash,
            'expected_total' => [$input->expectedTotal->amountMinor, $input->expectedTotal->currency->code],
            'seller_ref' => $input->sellerRef,
            'sale_terms_version' => $input->saleTermsVersion,
            'rules_version' => $input->rulesVersion,
        ]);

        return $this->transactions->run(function () use ($input, $fingerprint): PlacementReceipt {
            $this->termsGuard->shared();

            return $this->receipts->once(
                self::CONFIRM_SCOPE,
                $input->idempotencyKey,
                $fingerprint,
                function () use ($input): PlacementReceipt {
                    try {
                        return $this->transactions->run(fn (): PlacementReceipt => $this->executeConfirm($input));
                    } catch (ConfirmedRejection $rejection) {
                        return $rejection->toReceipt($input);
                    }
                },
                self::encodeReceipt(...),
                self::decodeReceipt(...),
            );
        }, lockTimeoutMs: 3000);
    }

    public function acceptedForOrder(OrderId $id): ?AcceptedOffer
    {
        return $this->offers->acceptedForOrder($id);
    }

    private function executeConfirm(ConfirmOffer $input): PlacementReceipt
    {
        $cart = $this->carts->lock($input->cart->value);

        if ($cart->state === CartState::Converted) {
            throw new ConfirmedRejection('cart_already_placed', "Cart '{$cart->id}' has already been placed.");
        }

        $offer = $this->offers->lock($input->offerId);

        if ($offer === null || $offer->cartId !== $cart->id || $offer->scopeRef !== $input->scopeRef || $offer->subjectRef !== $input->subjectRef) {
            throw new ConfirmedRejection('quote_changed', 'Offer does not match cart, scope, or subject.');
        }

        if ($offer->acceptedOrderId !== null) {
            throw new ConfirmedRejection('cart_already_placed', "Offer '{$offer->offerId}' has already been accepted.");
        }

        if ($cart->version !== $offer->cartVersion || $cart->version !== $input->cartVersion) {
            throw new ConfirmedRejection('cart_changed', "Cart version {$cart->version} does not match expected {$input->cartVersion}.");
        }

        // Storage integrity check: stored terms must always match stored terms_hash.
        if (Fingerprint::of($offer->terms) !== $offer->termsHash) {
            throw new LogicException("Stored checkout offer '{$offer->offerId}' failed terms integrity check.");
        }

        if ($offer->termsHash !== $input->termsHash) {
            throw new ConfirmedRejection('quote_changed', 'Submitted terms hash does not match stored offer.');
        }

        $at = $this->now();

        if ($at < $offer->issuedAt || $at >= $offer->expiresAt) {
            throw new ConfirmedRejection('offer_expired', "Offer '{$offer->offerId}' has expired.");
        }

        if ($cart->lines === []) {
            throw new ConfirmedRejection('cart_changed', "Cart '{$cart->id}' is empty.");
        }

        try {
            $channel = $this->channels->assertActive($cart->channel, $cart->currency);
        } catch (CommerzException $e) {
            throw new ConfirmedRejection('quote_changed', $e->getMessage());
        }

        $store = $this->stores->find($channel->store);

        try {
            $quoted = $this->quoter->quoteCart($cart, $at);
        } catch (QuoteFailed $e) {
            if ($e->stage === 'delivery' && $cart->pickupPoint !== null) {
                throw new ConfirmedRejection('pickup_unavailable', $e->getMessage());
            }

            throw new ConfirmedRejection('quote_changed', $e->getMessage());
        } catch (ShippingAddressRequired|CommerzException $e) {
            throw new ConfirmedRejection('quote_changed', $e->getMessage());
        }

        $quote = $quoted->quote;

        try {
            $this->assertQuoteValid($cart, $quote);
        } catch (CommerzException $e) {
            throw new ConfirmedRejection('quote_changed', $e->getMessage());
        }

        try {
            $selectedPickup = $this->resolvePickup($cart, $quote, $at);
        } catch (CommerzException $e) {
            throw new ConfirmedRejection('pickup_unavailable', $e->getMessage());
        }

        $freshTerms = TermsV1::fromQuote(
            $cart,
            $quote,
            $channel,
            $store,
            $selectedPickup,
            $input->testMode,
            $input->aliases,
            $input->saleTermsVersion,
            $input->rulesVersion,
        );
        $freshTermsHash = Fingerprint::of($freshTerms);
        $freshExecutionRefs = TermsV1::executionRefs($store, $channel, $quote, $selectedPickup, $input->sellerRef);

        if (
            $freshTermsHash !== $offer->termsHash
            || ! TermsV1::executionRefsEqual($freshExecutionRefs, $offer->executionRefs)
            || ! $quote->total->equals($input->expectedTotal)
            || ! $quote->total->equals($offer->total)
        ) {
            throw new ConfirmedRejection('quote_changed', 'Offer terms or execution references changed before confirmation.');
        }

        // Re-check expiry immediately before writing (C7 T2 freshness guard).
        $acceptAt = $this->now();
        if ($acceptAt >= $offer->expiresAt) {
            throw new ConfirmedRejection('offer_expired', "Offer '{$offer->offerId}' expired before write.");
        }

        $placement = new Placement(
            $cart,
            $quote,
            $quote->appliedPromotions(),
            $channel,
            $store,
            $cart->customer === null ? null : $this->customers->find($cart->customer),
            $this->contributions->get(OrderNumberGenerator::KIND, $this->config->numberGenerator, OrderNumberGenerator::class),
            $acceptAt,
        );

        $placeCommand = new PlaceOrder($input->cart, $input->expectedTotal, $input->idempotencyKey, $input->actor);

        try {
            ['order' => $order, 'eventId' => $eventId] = $this->coordinator->placeSingleWithEvent($placeCommand, $placement);
            $this->carts->convert($cart, advanceVersion: true);
        } catch (InsufficientStock $e) {
            throw new ConfirmedRejection('insufficient_stock', $e->getMessage());
        } catch (CartAlreadyPlaced $e) {
            throw new ConfirmedRejection('cart_already_placed', $e->getMessage());
        } catch (CartChanged $e) {
            throw new ConfirmedRejection('cart_changed', $e->getMessage());
        }

        $this->offers->accept($offer->offerId, $order->id->value, $acceptAt);

        return new PlacementReceipt(
            status: PlacementReceipt::STATUS_PLACED,
            orderId: $order->id,
            orderNumber: $order->number,
            offerId: $offer->offerId,
            cartVersion: $cart->version,
            convertedCartVersion: $cart->version + 1,
            termsHash: $offer->termsHash,
            total: $order->total,
            eventId: $eventId,
            acceptedAt: $acceptAt,
            replayed: false,
            testMode: $input->testMode,
        );
    }

    /** @throws SellableNotPurchasable|ShippingAddressRequired|DeliveryRequired */
    private function assertQuoteValid(CartRow $cart, QuoteResult $quote): void
    {
        $ships = false;

        foreach ($quote->lines as $line) {
            if (! $line->sellable->purchasable) {
                throw new SellableNotPurchasable($line->sellable->ref, $line->sellable->unavailableReason);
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
    }

    private function resolvePickup(CartRow $cart, QuoteResult $quote, DateTimeImmutable $at): ?SelectedPickup
    {
        if ($cart->pickupPoint === null) {
            return null;
        }

        if ($this->checkedPickup === null) {
            throw new QuoteFailed('delivery', 'pickup_unavailable', 'Pickup validation port is not available.');
        }

        $methodCode = $cart->deliveryMethod ?? $quote->delivery?->methodCode;

        if ($methodCode === null || $methodCode === '') {
            throw new QuoteFailed('delivery', 'method_unavailable', 'Delivery method is required for pickup.');
        }

        $goods = $quote->totals->subtotal->minus($quote->totals->discountTotal);
        $parcel = new Parcel(
            CartQuoter::quotedShippingWeight($quote->lines),
            $goods->isNegative() ? Money::zero($cart->currency) : $goods,
        );

        return $this->checkedPickup->resolve(
            $cart->context($at),
            new PickupChoice(
                $methodCode,
                $cart->pickupPoint->mode,
                $cart->pickupPoint->provider,
                $cart->pickupPoint->pointId,
                $cart->pickupPoint->recipientName,
                $cart->pickupPoint->recipientPhone,
            ),
            $parcel,
        );
    }

    /** @return array<string, mixed> */
    private static function encodeReceipt(PlacementReceipt $receipt): array
    {
        return [
            'schema' => self::RECEIPT_SCHEMA,
            'status' => $receipt->status,
            'order_id' => $receipt->orderId?->value,
            'order_number' => $receipt->orderNumber,
            'offer_id' => $receipt->offerId,
            'cart_version' => $receipt->cartVersion,
            'converted_cart_version' => $receipt->convertedCartVersion,
            'terms_hash' => $receipt->termsHash,
            'total_minor' => $receipt->total?->amountMinor,
            'currency' => $receipt->total?->currency->code,
            'event_id' => $receipt->eventId,
            'accepted_at' => $receipt->acceptedAt?->format('Y-m-d\TH:i:s.uP'),
            'rejection_code' => $receipt->rejectionCode,
            'rejection_message' => $receipt->rejectionMessage,
            'test_mode' => $receipt->testMode,
        ];
    }

    /** @param  array<array-key, mixed>  $stored */
    private static function decodeReceipt(array $stored): PlacementReceipt
    {
        $schema = $stored['schema'] ?? null;
        if ($schema !== self::RECEIPT_SCHEMA) {
            throw new LogicException('Unknown confirm_offer receipt schema.');
        }

        $status = $stored['status'] ?? null;
        $offerId = $stored['offer_id'] ?? null;
        $cartVersion = $stored['cart_version'] ?? null;
        $termsHash = $stored['terms_hash'] ?? null;

        if (! is_string($status) || ! is_string($offerId) || ! is_int($cartVersion) || ! is_string($termsHash)) {
            throw new LogicException('Corrupt confirm_offer receipt payload.');
        }

        $orderIdRaw = $stored['order_id'] ?? null;
        $orderNumberRaw = $stored['order_number'] ?? null;
        $convertedVersionRaw = $stored['converted_cart_version'] ?? null;
        $totalMinorRaw = $stored['total_minor'] ?? null;
        $currencyRaw = $stored['currency'] ?? null;
        $eventIdRaw = $stored['event_id'] ?? null;
        $acceptedAtRaw = $stored['accepted_at'] ?? null;
        $rejectionCodeRaw = $stored['rejection_code'] ?? null;
        $rejectionMessageRaw = $stored['rejection_message'] ?? null;
        $testModeRaw = $stored['test_mode'] ?? false;

        $total = is_int($totalMinorRaw) && is_string($currencyRaw)
            ? Money::ofMinor($totalMinorRaw, Currency::of($currencyRaw))
            : null;

        return new PlacementReceipt(
            status: $status,
            orderId: is_string($orderIdRaw) ? new OrderId($orderIdRaw) : null,
            orderNumber: is_string($orderNumberRaw) ? $orderNumberRaw : null,
            offerId: $offerId,
            cartVersion: $cartVersion,
            convertedCartVersion: is_int($convertedVersionRaw) ? $convertedVersionRaw : null,
            termsHash: $termsHash,
            total: $total,
            eventId: is_string($eventIdRaw) ? $eventIdRaw : null,
            acceptedAt: is_string($acceptedAtRaw) ? new DateTimeImmutable($acceptedAtRaw) : null,
            rejectionCode: is_string($rejectionCodeRaw) ? $rejectionCodeRaw : null,
            rejectionMessage: is_string($rejectionMessageRaw) ? $rejectionMessageRaw : null,
            replayed: true,
            testMode: is_bool($testModeRaw) && $testModeRaw,
        );
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
