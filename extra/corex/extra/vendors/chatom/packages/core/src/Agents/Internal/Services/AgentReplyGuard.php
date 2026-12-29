<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Data\AgentInvocation;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Support\Internal\KeyShape;
use Packman\Attributes\Internal;

/** Channel and trigger locks come before the delivery lease, matching edit and purge. */
#[Internal]
final readonly class AgentReplyGuard
{
    public function __construct(private DeliveryClaim $claim, private AgentInvocation $invocation,
        private SpaceTransactions $transactions, private SpaceDefinitions $spaces,
        private AgentEligibility $eligibility, private RelayTenant $tenants) {}

    /**
     * Take the channel row, then the trigger message, before the delivery lease.
     * Edit and purge lock that pair first. Locking the lease first deadlocks and the driver abort becomes DELIVERY_HANDLER_EXCEPTION.
     */
    public function lockAhead(): void
    {
        $connection = $this->transactions->connection($this->invocation->space);
        $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space, 'channels'))
            ->where('id', $this->key($this->invocation->channel->value))->lockForUpdate()->first(['id']);
        $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space, 'messages'))
            ->where('id', $this->key($this->invocation->message->id->value))->where('channel_id', $this->key($this->invocation->channel->value))
            ->lockForUpdate()->first(['id']);
    }

    /** The reply row, after the channel lock is already held and the slot id is known. */
    public function lockReply(string $messageId): void
    {
        $this->transactions->connection($this->invocation->space)
            ->table(DeliveryStorage::table($this->spaces, $this->invocation->space, 'messages'))
            ->where('id', $this->key($messageId))->where('channel_id', $this->key($this->invocation->channel->value))
            ->lockForUpdate()->first(['id']);
    }

    public function fence(): void
    {
        $this->tenants->verify($this->claim->tenant);
        $connection = $this->transactions->connection($this->invocation->space);
        $row = $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space))
            ->where('delivery_id', $this->claim->record->deliveryId->value)->where('originating_space', $this->invocation->space->value)
            ->where('status', 'leased')->where('lease_token', $this->claim->token)
            ->where('leased_until', '>', DeliveryClock::now($connection))->whereNull('cancel_requested_at')->lockForUpdate()->first(['delivery_id']);

        if ($row === null) {
            throw new AgentReplyException('AGENT_INVOCATION_LEASE_LOST');
        }
    }

    public function authorize(): void
    {
        $connection = $this->transactions->connection($this->invocation->space);
        // A concurrent hide/delete serializes with publishing a new reply, including on repeatable-read databases.
        $trigger = $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space, 'messages'))
            ->where('id', $this->key($this->invocation->message->id->value))->where('channel_id', $this->key($this->invocation->channel->value))
            ->whereNull('deleted_at')->lockForUpdate()->first(['status']);

        if ($trigger === null || in_array($trigger->status, ['pending', 'hidden'], true)) {
            throw new AgentReplyException('AGENT_TRIGGER_NOT_VISIBLE');
        }

        if (($reason = $this->eligibility->refusal($this->invocation)) !== null) {
            throw new AgentReplyException($reason);
        }
    }

    private function key(string $id): string|int
    {
        return KeyShape::bind($this->spaces->get($this->invocation->space)->idStrategyKey(), $id);
    }
}
