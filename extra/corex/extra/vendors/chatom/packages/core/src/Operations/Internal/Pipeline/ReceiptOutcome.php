<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Packman\Attributes\Internal;
use Throwable;

/**
 * Result of the receipt-scoped part of one operation. A failure of the work is deferred: the rolled-back
 * receipt row must commit with the transaction, and only then is the cause rethrown to the caller.
 */
#[Internal]
final readonly class ReceiptOutcome
{
    private function __construct(
        public bool $ran,
        public ?Throwable $deferred,
    ) {}

    public static function ran(): self
    {
        return new self(ran: true, deferred: null);
    }

    public static function replayed(): self
    {
        return new self(ran: false, deferred: null);
    }

    public static function failed(Throwable $cause): self
    {
        return new self(ran: false, deferred: $cause);
    }
}
