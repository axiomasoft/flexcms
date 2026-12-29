<?php

declare(strict_types=1);

namespace FlexCMS\Trust\Verify\Data;

final readonly class ReceiptDecision
{
    public function __construct(
        public string $decision,
        public SequenceFloor $floor,
        public VerifiedReceipt $receipt,
    ) {}
}
