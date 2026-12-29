<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * forum.flag-post / Persist: records a community flag (report) on a forum post. A member may flag a given post ONCE —
 * a repeat refreshes the open flag instead of failing. The post must belong to a forum topic (else 422).
 */
#[Internal]
final readonly class PersistFlagPost implements Stage
{
    public function __construct(
        private ForumFlagStoreRepository $store,
        private ForumTopicReadRepository $topics,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof FlagPostCommand);
        // Again right before the write by the post's key: no stage after Reauthorize retargets the flag.
        $this->guard->assertInChannel($context, $command->message, 'channel_id', $command->channel);
        // Re-read under lock: a post deleted since the route resolved it is gone, a withheld one is flaggable only by a moderator.

        if (! $this->topics->findByChannelId($command->channel->id->value) instanceof ForumTopic) {
            throw ValidationException::withMessages([
                'message_id' => ['The post does not belong to a forum topic.'],
            ]);
        }

        $flag = $this->store->flag(
            messageId: $command->message->id->value,
            flaggerMemberId: $this->actors->refOf($command->flagger),
            reason: $command->reason,
        );
        $context->put($flag);

        if ($flag->wasRecentlyCreated || $flag->wasChanged('resolved_at')) {
            $context->put(ForumEventFacts::topic('flag.created', $command->channel->id->value, [
                'flag_id' => StoredValue::string($flag->getKey()), 'topic_id' => $command->channel->id->value,
                'message_id' => $command->message->id->value, 'status' => 'open', 'reopened' => ! $flag->wasRecentlyCreated,
            ]));
        } elseif (! $flag->wasChanged('reason')) {
            $context->markUnchanged();
        }
    }
}
