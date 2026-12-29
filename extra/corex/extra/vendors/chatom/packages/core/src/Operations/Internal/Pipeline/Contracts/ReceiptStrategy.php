<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

/**
 * Idempotency of one operation whose command may carry a client key (message.send, node.act).
 */
#[Internal]
interface ReceiptStrategy
{
    /** The receipt key and fingerprint; null when the command carries no client key (no receipt). */
    public function intent(OperationContext $context): ?ReceiptIntent;

    /** What the receipt records once the work ran (called inside the receipt, after Record). */
    public function completion(OperationContext $context): ReceiptCompletion;

    /** Put the facts of an earlier committed run on the context (e.g. the visible original message). */
    public function replay(OperationContext $context, ReceiptResult $result): void;
}
