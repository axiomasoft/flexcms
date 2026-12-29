<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Typed outcome of one claim. Command orchestrators branch on the code.
 * The cause is set when a domain failure was recorded as `rolled_back`.
 */
#[Internal]
final readonly class ReceiptResult
{
    public function __construct(
        public ReceiptCode $code,
        public ?IdempotencyReceipt $receipt = null,
        public ?Throwable $cause = null,
    ) {}

    public function ranDomainWork(): bool
    {
        return $this->code === ReceiptCode::Created || $this->code === ReceiptCode::Unchanged;
    }
}
