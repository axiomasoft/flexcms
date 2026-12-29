<?php

declare(strict_types=1);

namespace Chatom\Operations\Contracts;

use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Idempotency of a plugin operation whose command may carry a client key. Core stores the receipt in the space
 * transaction (the same store as message.send): a retry with the same key and intent replays, a different intent
 * conflicts, and a failed run leaves nothing behind.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReceiptPolicy
{
    /** The receipt key and fingerprint intent; null when the command carries no client key (no receipt). */
    public function intent(OperationContext $context): ?ReceiptRequest;

    /** The resource the committed run produced; recorded on the receipt and handed back on replay. */
    public function completion(OperationContext $context): ReceiptResource;

    /** Put the facts of the earlier committed run on the context (the run did not execute now). */
    public function replay(OperationContext $context, ReceiptReplay $replay): void;
}
