<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Operations\Enums\ReceiptCode;
use Packman\Attributes\Internal;

/**
 * Fact put by the receipt gate on every run: created/unchanged (work ran now) or replayed/unchanged
 * (an earlier run with the same client key).
 */
#[Internal]
final readonly class ReceiptVerdict
{
    public function __construct(
        public ReceiptCode $code,
        public bool $ranNow,
        public ?string $deliveryIntentId = null,
    ) {}
}
