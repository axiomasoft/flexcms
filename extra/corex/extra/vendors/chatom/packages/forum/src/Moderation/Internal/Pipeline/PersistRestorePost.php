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
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationReadRepository;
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
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * forum.restore-post / Persist: reverts a hidden forum post to the status it held before the hide (read from the
 * hide's audit row), in the operation's one transaction, and records a restore audit row. Restoring a post that is
 * not hidden is a 422. The grant is re-checked on the locked row, like the hide.
 */
#[Internal]
final readonly class PersistRestorePost implements Stage
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumModerationReadRepository $auditReads,
        private ActorDirectory $actors,
        private RecomputeTopicScoresService $scores,
        private ForumTopicReadRepository $topics,
        private MessageReadLocks $readLocks,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof RestorePostCommand);

        $messageId = $command->message->id->value;
        $channelId = $command->message->channel->value;
        $actorId = $this->actors->refOf($command->actor);

        $locked = $context->get(LockedMessage::class);

        if ($locked->snapshot->status !== MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is not hidden.'],
            ]);
        }

        $restoreTo = $this->restoreTarget($messageId);
        $result = $this->messages->transition($context, $context->get(AuthorizedChannel::class), $locked,
            new TransitionMessageStatus(MessageId::from($messageId), $command->expectedRevision, $restoreTo));

        if ($result->changed) {
            $this->audit->record(
                messageId: $messageId,
                action: ForumModerationAction::ACTION_RESTORE,
                actorId: $actorId,
                prevStatus: MessageStatus::Hidden->value,
                newStatus: $restoreTo->value,
            );
        }

        // A withheld post leaves (and a restored one rejoins) the reply count, vote sum and accepted bonus of the
        // scores. Rescored now, in this transaction: a score left for the next rerank would still count a post no
        // reader is shown, and its drop afterwards would tell that it existed (ranks are of the stream).
        $scope = $this->readLocks->fromOperation($context, [$context->get(LockedChannel::class)]);
        $this->scores->recompute($this->topics->lockOfChannel($channelId), $scope);

        $context->put(new ModeratedPost($result->message));

        if ($result->changed && ! $result->message->status->isHiddenFromStream()) {
            $context->put(ForumEventFacts::topic('post.restored', $channelId, [
                'topic_id' => $channelId, 'message_id' => $messageId, 'status' => $result->message->status->value,
                'revision' => $result->message->revision,
            ], $result->message->revision));
        }
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'restore',
            ],
        ));
    }

    private function restoreTarget(string $messageId): MessageStatus
    {
        $prev = $this->auditReads->lastHidePrevStatus($messageId);

        $status = $prev !== null ? MessageStatus::tryFrom($prev) : null;

        // Pending remains withheld after restoring a moderation hide.
        if ($status === null || $status === MessageStatus::Hidden) {
            return MessageStatus::Sent;
        }

        return $status;
    }
}
