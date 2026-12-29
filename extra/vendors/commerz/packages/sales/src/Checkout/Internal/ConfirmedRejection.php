<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Internal control-flow exception signalling one of the six finalized C7 domain rejections
 * so the nested transaction savepoint rolls back while the outer receipt stores the refusal.
 */
#[Internal]
final class ConfirmedRejection extends RuntimeException
{
    public function __construct(
        public readonly string $rejectionCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public function toReceipt(ConfirmOffer $input): PlacementReceipt
    {
        return new PlacementReceipt(
            status: PlacementReceipt::STATUS_REJECTED,
            orderId: null,
            orderNumber: null,
            offerId: $input->offerId,
            cartVersion: $input->cartVersion,
            convertedCartVersion: null,
            termsHash: $input->termsHash,
            total: null,
            eventId: null,
            acceptedAt: null,
            rejectionCode: $this->rejectionCode,
            rejectionMessage: $this->getMessage(),
            replayed: false,
            testMode: $input->testMode,
        );
    }
}
