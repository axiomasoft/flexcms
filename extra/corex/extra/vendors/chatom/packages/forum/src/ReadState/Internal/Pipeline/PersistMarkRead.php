<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * forum.mark-read / Persist: advances the reader's read watermark on a topic. The target is an explicit post number
 * (clamped to the topic's latest) or a message id resolved to its ordinal; a message outside the topic is a 422. The
 * watermark only ever moves forward.
 */
#[Internal]
final readonly class PersistMarkRead implements Stage
{
    public function __construct(
        private ForumReadStateReadRepository $reads,
        private ForumReadStateStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof MarkTopicReadCommand);

        $channelId = $command->channel->id->value;
        $actor = $this->actors->refOf($command->reader);
        $before = $this->reads->watermarksFor($actor, [$channelId])[$channelId] ?? 0;

        $postNumber = $this->resolvePostNumber(command: $command, channelId: $channelId);
        $unreadBefore = $postNumber <= $before ? ($this->reads->unreadCountsFor($actor, [$channelId])[$channelId] ?? 0) : null;
        $state = $this->store->advanceWatermark(
            memberId: $actor,
            channelId: $channelId,
            postNumber: $postNumber,
            readAt: Date::now(),
            cursor: $this->reads->cursorAtPostNumber($channelId, $postNumber),
        );
        $context->put($state);

        if ($state->last_seen_post_number <= $before
            && $unreadBefore !== null
            && ($this->reads->unreadCountsFor($actor, [$channelId])[$channelId] ?? 0) >= $unreadBefore
        ) {
            $context->markUnchanged();

            return;
        }
        $context->put(ForumEventFacts::topic('read.advanced', $channelId, [
            'topic_id' => $channelId, 'last_seen_post_number' => $state->last_seen_post_number,
        ]));
    }

    private function resolvePostNumber(MarkTopicReadCommand $command, string $channelId): int
    {
        if ($command->messageId !== null) {
            $ordinal = $this->reads->postNumberOf(channelId: $channelId, messageId: $command->messageId);

            if ($ordinal === null) {
                throw ValidationException::withMessages([
                    'message_id' => ['The given message does not belong to this topic.'],
                ]);
            }

            return $ordinal;
        }

        $latest = $this->reads->latestPostNumber(channelId: $channelId);

        return max(0, min((int) $command->postNumber, $latest));
    }
}
