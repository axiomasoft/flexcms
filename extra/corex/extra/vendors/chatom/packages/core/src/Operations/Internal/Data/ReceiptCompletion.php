<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Packman\Attributes\Internal;

/**
 * What the domain callback bound on a successful attempt. `created` and
 * `unchanged` are the only committed outcomes.
 */
#[Internal]
final readonly class ReceiptCompletion
{
    public function __construct(
        public ReceiptCode $outcome,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public ?string $deliveryIntentId = null,
    ) {
        if ($outcome !== ReceiptCode::Created && $outcome !== ReceiptCode::Unchanged) {
            throw ReceiptIntentException::forMessage('A committed receipt outcome must be created or unchanged.');
        }
    }
}
