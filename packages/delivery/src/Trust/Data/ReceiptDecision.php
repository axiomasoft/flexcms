<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

final readonly class ReceiptDecision
{
    public function __construct(
        public string $decision,
        public SequenceFloor $floor,
        public VerifiedReceipt $receipt,
    ) {}
}
