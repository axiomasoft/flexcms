<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Forum\Internal\Pipeline\Facts\ModeratedPost;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * forum.hide-post / Persist: hides a forum post as a moderator action, in the operation's one transaction:
 *   1. flips the message status to MessageStatus::Hidden (the core moderation gate) through the core MessageTransitions
 *      contract — never a raw Model::update, so the write lands in the right per-space schema;
 *   2. records ONE append-only forum_moderation audit row capturing the transition (prev_status -> 'hidden'), the actor
 *      and the optional reason_code + note;
 *   3. resolves ANY open community flags on the post — a hidden post is dealt with, so its reports drop out of the
 *      moderation queue.
 *
 * The status the post held BEFORE the hide is captured first so restore can revert to it — it is stored on the audit
 * row (prev_status), the single source restore reads.
 *
 * Idempotence: hiding an already-hidden post is rejected with a 422 (there is nothing to hide and re-hiding would
 * corrupt the restore target by recording prev='hidden'). The grant is re-checked on the locked row: the Authorize
 * stage ran before the lock, and a role change in between must not slip a hide through.
 */
#[Internal]
final readonly class PersistHidePost implements Stage
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumFlagStoreRepository $flags,
        private ActorDirectory $actors,
        private RecomputeTopicScoresService $scores,
        private ForumTopicReadRepository $topics,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof HidePostCommand);

        $messageId = $command->message->id->value;
        $channelId = $command->message->channel->value;
        $actorId = $this->actors->refOf($command->actor);

        $locked = $context->get(LockedMessage::class);
        $prevStatus = $locked->snapshot->status;

        if ($prevStatus === MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is already hidden.'],
            ]);
        }

        $result = $this->messages->transition($context, $context->get(AuthorizedChannel::class), $locked,
            new TransitionMessageStatus(MessageId::from($messageId), $command->expectedRevision, MessageStatus::Hidden, $command->reasonCode));

        if ($result->changed) {
            $this->audit->record(
                messageId: $messageId,
                action: ForumModerationAction::ACTION_HIDE,
                actorId: $actorId,
                prevStatus: $prevStatus->value,
                newStatus: MessageStatus::Hidden->value,
                reasonCode: $command->reasonCode,
                note: $command->note,
            );

            $this->flags->resolveAllForMessage(
                messageId: $messageId,
                resolverMemberId: $actorId,
                resolvedAt: Date::now(),
            );
        }

        // A withheld post leaves (and a restored one rejoins) the reply count, vote sum and accepted bonus of the
        // scores. Rescored now, in this transaction: a score left for the next rerank would still count a post no
        // reader is shown, and its drop afterwards would tell that it existed (ranks are of the stream).
        $scope = resolve(MessageReadLocks::class)->fromOperation($context, [$context->get(LockedChannel::class)]);
        $this->scores->recompute($this->topics->lockOfChannel($channelId), $scope);

        $context->put(new ModeratedPost($result->message));

        if ($result->changed && ! $prevStatus->isHiddenFromStream()) {
            $context->put(ForumEventFacts::topic('post.hidden', $channelId, [
                'topic_id' => $channelId, 'message_id' => $messageId, 'status' => 'hidden',
                'revision' => $result->message->revision,
            ], $result->message->revision));
        }
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'hide',
                'reason_code' => $command->reasonCode ?? '',
            ],
        ));
    }
}
