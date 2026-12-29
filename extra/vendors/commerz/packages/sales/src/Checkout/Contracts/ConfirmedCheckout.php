<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Contracts;

use Commerz\Sales\Checkout\Data\AcceptedOffer;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\OfferView;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Orders\Data\OrderId;
use Packman\Attributes\Api;

/**
 * Confirmed checkout protocol (C7 / T14): persists a canonical terms snapshot on quote, verifies full terms hash,
 * execution refs, version, and expiry inside a PostgreSQL transaction before reserving stock and placing the order,
 * and returns an immutable placement receipt.
 */
#[Api(since: '0.1')]
interface ConfirmedCheckout
{
    public function quote(QuoteOffer $query): OfferView;

    public function confirm(ConfirmOffer $input): PlacementReceipt;

    /** Returns the accepted offer snapshot for an order, or null for legacy orders without an offer record. */
    public function acceptedForOrder(OrderId $id): ?AcceptedOffer;
}
