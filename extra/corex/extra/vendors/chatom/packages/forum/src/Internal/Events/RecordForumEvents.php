<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Events;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\IntegrationEvent;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RecordForumEvents implements Stage
{
    public function __construct(private IntegrationEvents $events, private MessageStreamAggregates $stream, private ChannelSnapshotReader $channels, private MessageReadLocks $locks) {}

    public function handle(OperationContext $context): void
    {
        if ($context->operation() === ForumPlugin::CREATE_TOPIC) {
            $topic = $context->get(ForumTopic::class);
            $id = (string) $topic->channel_id;
            $channel = $this->channels->find($context->space(), ChannelId::from($id));
            $events = ForumEventFacts::topic('topic.created', $id, [
                'topic_id' => $id, 'first_message_id' => (string) $topic->first_message_id, 'slug' => $topic->slug,
                'category_id' => $topic->category_id === null ? null : (string) $topic->category_id, 'forum_mode' => $topic->forum_mode,
            ], $channel?->revision)->events;
        } else {
            $events = $context->has(ForumEventFacts::class) ? $context->get(ForumEventFacts::class)->events : [];
        }
        foreach ($events as $event) {
            $data = $event->data;
            $topic = $data['topic_id'] ?? null;
            $skip = false;

            if (in_array($event->name, ['topic.created', 'answer.accepted', 'vote.changed', 'post.restored'], true)) {
                foreach (['first_message_id', 'message_id', 'accepted_message_id', 'previous_accepted_message_id'] as $field) {
                    if (! isset($data[$field])) {
                        continue;
                    }
                    $scope = $context->has(LockedChannel::class) ? $this->locks->fromOperation($context, [$context->get(LockedChannel::class)]) : null;
                    $visible = $this->stream->visibleIds($context->space(), [new MessageReferenceId(ChannelId::from(StoredValue::string($topic)), MessageId::from(StoredValue::string($data[$field])))],
                        $scope instanceof MessageReadLockScope ? MessageReadConsistency::CurrentLocked : MessageReadConsistency::Snapshot, $scope);

                    if ($visible === []) {
                        if (str_contains($field, 'accepted_message_id')) {
                            $data[$field] = null;
                        } else {
                            $skip = true;
                        }
                    }
                }
            }

            if (! $skip) {
                $this->events->record($context, new IntegrationEvent('chatom.forum.'.$event->name, $event->name, $event->subject, $data, $event->resourceRevision));
            }
        }
    }
}
