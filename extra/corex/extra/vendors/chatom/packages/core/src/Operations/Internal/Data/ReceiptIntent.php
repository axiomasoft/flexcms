<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Services\OperationFingerprint;
use Packman\Attributes\Internal;

/**
 * One caller attempt. The fingerprint is not part of the unique key.
 * An empty caller key is not a receipt.
 */
#[Internal]
final readonly class ReceiptIntent
{
    public function __construct(
        public ActorRef $actor,
        public string $operation,
        public string $targetKey,
        public string $clientKey,
        public OperationFingerprint $fingerprint,
    ) {
        foreach ([
            'operation' => $operation,
            'target_key' => $targetKey,
            'client_key' => $clientKey,
        ] as $name => $value) {
            if ($value === '') {
                throw ReceiptIntentException::forMessage("Receipt {$name} must not be empty.");
            }
        }
    }
}
