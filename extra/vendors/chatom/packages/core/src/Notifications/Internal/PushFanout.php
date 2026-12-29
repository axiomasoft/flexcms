<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryProgress;
use Chatom\Outbox\Internal\DeliveryRows;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\Services\ConnectionWork;
use Chatom\Support\Internal\Values;
use LogicException;
use Packman\Attributes\Internal;

/** Exactly one bounded raw page per claim; children and advancing checkpoint share the transaction. */
#[Internal]
final readonly class PushFanout implements DeliveryHandler
{
    public function __construct(private DeliveryClaim $claim, private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces, private DeliveryRows $writer, private DeliveryProgress $progress,
        private TenantContext $tenants, private RelayTenant $relayTenant, private PushDestination $destination, private ChannelRepository $channels) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $this->relayTenant->verify($this->claim->tenant);
        PushPayload::verify($delivery, $this->tenants);

        if ($delivery->destinationKey !== PushIdentity::parent(Values::string($delivery->payload['channel_id']), Values::string($delivery->payload['driver']))) {
            return DeliveryResult::permanentFailure('PUSH_PARENT_IDENTITY_INVALID');
        }

        if (! $this->destination->compatible($delivery)) {
            return DeliveryResult::permanentFailure('PUSH_DESTINATION_CHANGED');
        }
        $db = $this->transactions->connection($delivery->space);

        if ($db->transactionLevel() !== 0 || $db->getPdo()->inTransaction()) {
            throw new LogicException('PUSH_FANOUT_OUTER_TRANSACTION');
        }

        return ConnectionWork::run($db, function () use ($delivery, $db): DeliveryResult {
            $row = $db->table(DeliveryStorage::table($this->spaces, $delivery->space))
                ->where('delivery_id', $delivery->deliveryId->value)->where('originating_space', $delivery->space->value)
                ->where('consumer_key', 'core.push.fanout')->where('status', 'leased')->where('lease_token', $this->claim->token)
                ->where('leased_until', '>', DeliveryClock::now($db))->lockForUpdate()->first(['progress', 'cancel_requested_at']);

            if ($row === null || $row->cancel_requested_at !== null) {
                throw new LogicException('PUSH_FANOUT_LEASE_LOST');
            }
            $checkpoint = $row->progress === null ? [] : Values::record(json_decode(Values::string($row->progress), true, flags: JSON_THROW_ON_ERROR));
            $cursor = $checkpoint['last_member_id'] ?? null;
            $p = $delivery->payload;

            if ($cursor !== null && ! is_string($cursor) && ! is_int($cursor)) {
                throw new LogicException('DELIVERY_PROGRESS_INVALID');
            }
            $raw = $this->channels->notificationPage(Values::string($p['channel_id']), Values::integer($p['message_position']), $cursor, $delivery->space->value);

            if ($raw->isEmpty()) {
                return DeliveryResult::succeeded();
            }
            // Capture exhaustion from the raw lookahead, independently of the processed/eligible page.
            $hasMore = $raw->count() > 100;
            $page = $raw->take(100);
            $sender = PushPayload::actor($p['sender']);
            $children = [];
            foreach ($page as $member) {
                $actor = ActorRef::of(Values::string($member->actor_type), Values::string($member->actor_id));

                if ($member->left_at !== null || ! $member->notifications || ($actor->type === $sender->type && $actor->id === $sender->id)) {
                    continue;
                }
                $position = Values::integer($member->notification_join_position);
                $children[] = ['destination' => PushIdentity::recipient(Values::string($p['driver']), $actor, $position),
                    'payload' => [...$p, 'member_id' => Values::string($member->id), 'recipient' => ['type' => $actor->type, 'id' => $actor->id], 'notification_join_position' => (string) $position]];
            }
            $this->writer->stagePushPage($delivery->space, $delivery->source, $children);
            $last = $page->last();

            if ($last === null || ! $this->progress->store($delivery->space, $delivery->deliveryId, $this->claim->token, ['last_member_id' => Values::string($last->id)])) {
                throw new LogicException('DELIVERY_CONTINUATION_WITHOUT_PROGRESS');
            }
            $this->relayTenant->verify($this->claim->tenant);

            // Immediate release uses DB now in settlement; the hint is the already captured DB claim time.
            return $hasMore ? DeliveryResult::continued($this->claim->renewalDeadline->modify('-'.($this->claim->definition->leaseSeconds * 2).' seconds')) : DeliveryResult::succeeded();
        });
    }
}
