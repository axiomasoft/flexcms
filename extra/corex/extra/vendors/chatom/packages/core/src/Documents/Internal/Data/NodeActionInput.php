<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptCommand;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NodeActionInput implements CommittedReceiptCommand, OperationCommand
{
    /** @param scalar|array<array-key, mixed>|null $value */
    public function __construct(public string $messageId, public string $channelId, public string $space, public string $instanceId, public string $actionId, public mixed $value, public Actor $actor, public ?string $idempotencyKey = null, public bool $receiptOnly = false) {}

    public function requiresCommittedReceipt(): bool
    {
        return $this->receiptOnly;
    }

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->actor, 'channel' => $this->channelId, 'message' => $this->messageId, 'node' => $this->instanceId, 'action' => $this->actionId, 'receipt' => $this->idempotencyKey, 'receipt_mode' => $this->receiptOnly ? 'committed' : 'claim'];
    }
}
