<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryRowStatus;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\OutboxRowStatus;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/** Content erasure at the authorized purge boundary; identity/hash tombstones are deliberately retained. */
#[Internal]
final readonly class CapturedMessageCleanup
{
    public function __construct(private SpaceTransactions $transactions, private SpaceDefinitions $spaces, private TenantContext $tenants) {}

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $connection = $this->transactions->connection($space);
        $owner = DeliveryStorage::owner($this->spaces, $space);
        $events = [];
        $invocations = [];
        $fingerprint = RelayTenant::fingerprint($this->tenants->current()?->value);
        // Historical message events may have come through any alias of this physical owner.
        $connection->table($owner->table('outbox'))->where('event', 'like', 'message.%')->where('payload->id', $message->id->value)->orderBy('id')->lockForUpdate()->chunkById(100, function ($rows) use ($connection, $owner, $message, &$events): void {
            foreach ($rows as $row) {
                $payload = Values::record(json_decode(Values::string($row->payload), true, flags: JSON_THROW_ON_ERROR));

                if (! str_starts_with(Values::string($row->event), 'message.') || ($payload['id'] ?? null) !== $message->id->value) {
                    continue;
                }
                $events[] = Values::string($row->event_id);
                $connection->table($owner->table('outbox'))->where('id', $row->id)->update([
                    'payload' => json_encode(['id' => $message->id->value, 'channel_id' => $message->channel->value, 'purged' => true], JSON_THROW_ON_ERROR),
                    'status' => OutboxRowStatus::Settled->value, 'updated_at' => DeliveryClock::now($connection),
                ]);
            }
        });
        // Pruning the parent outbox must not orphan captured companion content. Native message event IDs
        // retain their resource identity even when the event row has already been reclaimed.
        $eventResource = strtr($message->id->value, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $connection->table($owner->table('outbox_deliveries'))->where('scope->tenant_fingerprint', $fingerprint)
            ->where(fn (Builder $q) => $q->whereIn('source_event_id', $events)->orWhere('payload->message_id', $message->id->value)->orWhere('payload->message->id', $message->id->value)
                ->orWhereRaw("source_event_id LIKE ? ESCAPE '!'", ['message.%:'.$eventResource])
                ->orWhereRaw("source_event_id LIKE ? ESCAPE '!'", ['message.%:'.$eventResource.':%']))->orderBy('id')->lockForUpdate()->chunkById(100, function ($rows) use ($connection, $owner, $fingerprint, &$invocations): void {
                    foreach ($rows as $row) {
                        $scope = Values::record(json_decode(Values::string($row->scope), true, flags: JSON_THROW_ON_ERROR));

                        if (($scope['tenant_fingerprint'] ?? null) !== $fingerprint) {
                            continue;
                        }
                        $payload = Values::record(json_decode(Values::string($row->payload), true, flags: JSON_THROW_ON_ERROR));

                        if ($row->consumer_key === 'core.agent' && is_string($payload['invocation_key'] ?? null)) {
                            $invocations[] = $payload['invocation_key'];
                        }
                        $possible = $row->attempts > 0 || in_array($row->status, DeliveryRowStatus::values(DeliveryRowStatus::Leased, DeliveryRowStatus::Succeeded), true);
                        $connection->table($owner->table('outbox_deliveries'))->where('id', $row->id)->update([
                            'payload' => '{}', 'progress' => null,
                            'status' => $row->status === DeliveryRowStatus::Succeeded->value ? DeliveryRowStatus::Succeeded->value : DeliveryRowStatus::Cancelled->value,
                            'cancel_requested_at' => DeliveryClock::now($connection), 'cancel_reason' => 'RESOURCE_PURGED',
                            'last_error_code' => $possible ? 'RESOURCE_PURGED_AFTER_DISPATCH_POSSIBLE' : 'RESOURCE_PURGED',
                            'lease_token' => null, 'leased_until' => null, 'updated_at' => DeliveryClock::now($connection),
                        ]);
                    }
                });
        $slots = $connection->table($owner->table('agent_reply_slots'))->where('tenant_fingerprint', $fingerprint)
            ->where(fn (Builder $q) => $q->where('message_id', $message->id->value)->orWhereIn('invocation_key', $invocations))->lockForUpdate()->get(['id']);
        foreach ($slots as $slot) {
            $connection->table($owner->table('agent_reply_changes'))->where('slot_id', $slot->id)->update(['content' => '{}']);
            $connection->table($owner->table('agent_reply_slots'))->where('id', $slot->id)->update(['initial_content' => '{}']);
        }
    }
}
