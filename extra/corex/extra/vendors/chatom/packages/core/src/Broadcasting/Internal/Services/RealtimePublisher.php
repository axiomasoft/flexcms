<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Documents\Pipeline\NodeMutation;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

/** Captures delivery input in Record; no transport or queue work. */
#[Internal]
final readonly class RealtimePublisher
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private DriverSettings $drivers,
        private ChannelTypeRegistry $types,
        private BroadcastPrivacy $privacy,
        private ReadState $reads,
        private PayloadBudget $budget,
        private EventEnvelopeFactory $envelopes,
    ) {}

    /**
     * The marker is the rollout fence: old outbox hints have no captured obligation.
     *
     * @param  array{event: OutboxEvent, eventId: string, payload: array<string, mixed>, topic: ?string, resourceRevision: ?int, channelPosition: ?int}  $intent
     * @return list<array<string, mixed>>
     */
    public function capture(OperationContext $context, array $intent): array
    {
        $space = $this->spaces->get($context->space());
        $driver = $space->driverOverride('broadcast') ?? $this->drivers->broadcast;

        // Selection is declarative: a host factory may perform I/O, so resolve it only in the relay.
        if ($driver === 'null') {
            return [];
        }
        $event = $intent['event']->value;
        $payload = $intent['payload'];
        $channel = $payload['channel_id'] ?? $intent['topic'];

        if (! is_string($channel)) {
            return [];
        }
        $audience = $this->privacy->channelPolicy($context->space(), $channel);

        if ($audience === null) {
            return [];
        }
        $fields = match ($intent['event']) {
            OutboxEvent::MessageCreated => ['id', 'channel_id', 'sender', 'type', 'body', 'content', 'client_message_id'],
            OutboxEvent::MessageUpdated => ['id', 'channel_id', 'type', 'body', 'content', 'edited_at'],
            OutboxEvent::MessageDeleted => ['id', 'channel_id', 'scope'],
            OutboxEvent::MessageHidden, OutboxEvent::MessageRestored => ['id', 'channel_id', 'status'],
            OutboxEvent::ChannelCreated => ['channel_id', 'type', 'created_by'],
            OutboxEvent::ChannelUpdated => ['channel_id', 'name'],
            OutboxEvent::ChannelArchived => ['channel_id', 'archived_at'],
            OutboxEvent::MemberAdded => ['channel_id', 'member', 'role'],
            OutboxEvent::MemberRemoved => ['channel_id', 'member'],
            OutboxEvent::MemberRoleChanged => ['channel_id', 'member', 'role', 'previous_role'],
            OutboxEvent::ReactionAdded, OutboxEvent::ReactionRemoved => ['message_id', 'channel_id', 'emoji', 'reactor'],
            OutboxEvent::MessagePinned => ['message_id', 'channel_id', 'pinned_by'],
            OutboxEvent::MessageUnpinned => ['message_id', 'channel_id'],
            OutboxEvent::ExtensionUpdated => ['message_id', 'channel_id', 'instance_id', 'type', 'version', 'data', 'actor', 'idempotency_key'],
            OutboxEvent::MessageRead => ['channel_id', 'reader', 'last_read_message_id'],
        };
        $payload['channel_id'] = $channel;

        if ($intent['event'] === OutboxEvent::MessageCreated || $intent['event'] === OutboxEvent::MessageUpdated) {
            $message = $intent['event'] === OutboxEvent::MessageCreated
                ? $context->get(CompletedMessage::class)->message : $context->get(MessageMutation::class)->message;

            if (($intent['event'] === OutboxEvent::MessageCreated && $message->silent) || $message->status->isHiddenFromStream()) {
                return [];
            }
            $payload['content'] = $message->content->toArray();
            $payload['body'] = $message->body;

            if ($intent['event'] === OutboxEvent::MessageUpdated) {
                $payload['type'] = $message->type->value;
                $payload['edited_at'] = $message->editedAt?->format(DATE_ATOM);
            }
        }
        $data = array_intersect_key($payload, array_flip($fields));
        $viewer = $intent['event'] === OutboxEvent::MessageRead || ($payload['scope'] ?? null) === 'self';
        $id = $intent['eventId'];

        if ($intent['event'] === OutboxEvent::MessageRead) {
            if ($context->channelType() === null || ! $this->types->get($context->channelType())->readEvents) {
                return [];
            }
            $event = 'viewer.read';
            $id = 'viewer.read:'.$context->operationId();
            $data['unread_count'] = $this->reads->unreadCount(new UnreadCount(ChannelId::from($channel), $context->actor(), $context->space()));
        }
        $revision = $intent['resourceRevision'] ?? $payload['__resource_revision'] ?? null;
        $position = $intent['channelPosition'] ?? $payload['__channel_position'] ?? null;

        if (in_array($intent['event'], [OutboxEvent::MemberAdded, OutboxEvent::MemberRemoved, OutboxEvent::ReactionAdded, OutboxEvent::ReactionRemoved, OutboxEvent::ExtensionUpdated], true)) {
            $revision = null;
        }
        $envelope = $this->envelopes->wrap($event, $id, $data, $space->getId(),
            in_array($intent['event'], [OutboxEvent::MessageHidden, OutboxEvent::MessageRestored], true) ? null : $context->actor(),
            'channels/'.$channel, revision: is_int($revision) ? $revision : null,
            position: is_int($position) ? $position : null, shared: ! $viewer)->toArray();
        $snapshots = [$this->snapshot($context, $driver, $channel, $audience, $envelope, $viewer)];

        if ($intent['event'] === OutboxEvent::ExtensionUpdated && $context->has(NodeMutation::class)) {
            $state = $context->get(NodeMutation::class)->viewerState;

            if ($state !== null) {
                unset($data['data']);
                $data['viewer_state'] = $state;
                $snapshots[] = $this->snapshot($context, $driver, $channel, $audience,
                    $this->envelopes->wrap('viewer.extension_state', 'viewer.extension_state:'.$context->operationId(),
                        $data, $space->getId(), $context->actor(), 'channels/'.$channel, shared: false)->toArray(), true);
            }
        }

        return array_values(array_filter($snapshots, fn (array $snapshot): bool => $this->privacy->allows($context->space(), $snapshot)));
    }

    /** @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    private function snapshot(OperationContext $context, string $driver, string $channel, string $policy, array $envelope, bool $viewer): array
    {
        return [
            'version' => 1, 'destination_revision' => '1', 'audience_policy' => $viewer ? 'actor-v1' : 'channel-v1',
            'driver' => $driver, 'channel_id' => $channel, 'channel_policy' => $policy,
            'recipient' => $viewer ? get_object_vars($context->actor()) : null,
            'envelope' => $viewer ? $envelope : $this->budget->fit($envelope),
        ];
    }
}
