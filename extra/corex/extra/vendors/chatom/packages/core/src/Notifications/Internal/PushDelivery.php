<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Exceptions\ActorNotFoundException;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Documents\Internal\Services\PublicDocumentProjection;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Notifications\Contracts\IdempotentPushDriver;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;
use stdClass;

#[Internal]
final readonly class PushDelivery implements DeliveryHandler
{
    public function __construct(private DeliveryClaim $claim, private DeliveryLeases $leases, private PushDestination $destination,
        private ChannelRepository $channels, private TenantContext $tenants,
        private MessageSnapshotReader $snapshots, private ViewerMessageReader $messages, private ActorDirectory $actors, private ChannelAccess $access,
        private PresenceStore $presence, private ScopeResolver $scopes,
        private PublicDocumentProjection $publicDocuments) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        PushPayload::verify($delivery, $this->tenants);

        if (! $this->destination->compatible($delivery)) {
            return DeliveryResult::permanentFailure('PUSH_DESTINATION_CHANGED');
        }
        $p = $delivery->payload;
        $actor = PushPayload::actor($p['recipient'] ?? null);
        $sender = PushPayload::actor($p['sender'] ?? null);
        $position = $this->joinPosition($p['notification_join_position'] ?? null);

        if ($position === null || $delivery->destinationKey !== PushIdentity::recipient(Values::string($p['driver']), $actor, $position)) {
            return DeliveryResult::permanentFailure('PUSH_RECIPIENT_IDENTITY_INVALID');
        }

        if ($actor->type === $sender->type && $actor->id === $sender->id) {
            return DeliveryResult::cancelled('PUSH_SENDER_EXCLUDED');
        }

        // Prepare host/provider dependencies before reading the current recipient and message authority.
        // Store failures throw and retry. A failed presence lookup is never evidence of offline.
        if ($this->presence->exists($this->scopes->actorKey('online', $actor))) {
            return DeliveryResult::cancelled('PUSH_RECIPIENT_ONLINE');
        }

        try {
            $title = $this->actors->resolve($sender)->getChatomName();
        } catch (ActorNotFoundException|UnknownActorTypeException) {
            $title = 'New message';
        }
        $driver = $this->destination->driver(Values::string($p['driver']));

        if (! $driver instanceof PushDriver) {
            return DeliveryResult::permanentFailure('PUSH_DRIVER_UNAVAILABLE');
        }

        if (! $this->currentSeat($delivery, $actor, $position)) {
            return DeliveryResult::cancelled('PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED');
        }
        $channel = ChannelId::from(Values::string($p['channel_id']));
        $id = MessageId::from(Values::string($p['message_id']));

        // visibilityOf is classification, not a display grant. The owner policy must authorize this actor.
        try {
            $canView = $this->access->view($delivery->space, $channel, $actor);
        } catch (ActorNotFoundException|UnknownActorTypeException) {
            return DeliveryResult::cancelled('PUSH_RECIPIENT_UNAVAILABLE');
        }

        if (! $canView) {
            return DeliveryResult::cancelled('PUSH_MESSAGE_NOT_VISIBLE');
        }
        $message = $this->snapshots->find($delivery->space, $id);

        if (! $message instanceof MessageSnapshot || $message->channel->value !== $channel->value || $message->status->isHiddenFromStream()
            || ($this->messages->visibilityOf($delivery->space, $actor, [new MessageReferenceId($channel, $id)])[$id->value] ?? null) !== MessageReadVisibility::Visible) {
            return DeliveryResult::cancelled('PUSH_MESSAGE_NOT_VISIBLE');
        }

        // Channel policy and projection readers can perform host IO after the initial seat check.
        if (! $this->currentSeat($delivery, $actor, $position)) {
            return DeliveryResult::cancelled('PUSH_MEMBERSHIP_OR_PREFERENCE_CHANGED');
        }

        $content = $this->publicDocuments->document($message->content);
        $body = $content === $message->content ? $message->body : (new PlainTextRenderer)->render($content);
        $notification = new PushNotificationData($title, $body, [
            'channel_id' => $channel->value, 'message_id' => $id->value, 'event_id' => $delivery->sourceEventId, 'delivery_id' => $delivery->deliveryId->value,
        ]);

        if (! $this->leases->beforeSend($this->claim)) {
            return DeliveryResult::cancelled('PUSH_LEASE_OR_CANCELLATION_CHANGED');
        }

        if ($driver instanceof IdempotentPushDriver) {
            $driver->sendIdempotent($actor, $notification, $delivery->idempotencyKey);
        } else {
            $driver->send($actor, $notification);
        }

        return DeliveryResult::succeeded();
    }

    /** @phpstan-impure Reads current membership and preferences again after host IO. */
    private function currentSeat(DeliveryRecord $delivery, ActorRef $actor, int $position): bool
    {
        $payload = $delivery->payload;
        $seat = $this->channels->notificationSeat(Values::string($payload['member_id']), Values::string($payload['channel_id']), $actor, $delivery->space->value);

        return $seat instanceof stdClass && $seat->left_at === null && $seat->notifications
            && Values::integer($seat->notification_join_position) === $position && $position < $payload['message_position'];
    }

    private function joinPosition(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
            return null;
        }
        $position = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($position) ? $position : null;
    }
}
