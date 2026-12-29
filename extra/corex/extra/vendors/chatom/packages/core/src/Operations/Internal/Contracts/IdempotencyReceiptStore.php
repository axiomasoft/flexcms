<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Contracts;

use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Spaces\Space;
use Closure;
use Packman\Attributes\Internal;

/**
 * Connection-bound claim, finalize and replay for one receipt.
 * The store joins the caller's space transaction when one is already open.
 */
#[Internal]
interface IdempotencyReceiptStore
{
    /**
     * @param  Closure(IdempotencyReceipt):ReceiptCompletion  $work
     */
    public function execute(
        Space $space,
        ReceiptIntent $intent,
        Closure $work,
        ?string $isolation = null,
    ): ReceiptResult;
}
