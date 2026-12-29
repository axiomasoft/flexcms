<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Contracts;

use Chatom\Operations\Internal\Pipeline\ReceiptOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Closure;
use Packman\Attributes\Internal;

/**
 * Runs the receipt-scoped phases under the operation's idempotency receipt. Called inside the space
 * transaction, after Lock. Without a client key it just runs the work.
 */
#[Internal]
interface ReceiptGate
{
    /** @param  Closure(): void  $work */
    public function execute(ReceiptStrategy $policy, OperationContext $context, Closure $work): ReceiptOutcome;
}
