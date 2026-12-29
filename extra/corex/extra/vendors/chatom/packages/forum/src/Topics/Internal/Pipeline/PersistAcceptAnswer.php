<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Forum\Internal\Events\ForumEventFacts;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/**
 * forum.accept-answer / Persist: marks a single post as a topic's accepted answer.
 *
 * The pointer is SINGLE: a topic has at most one accepted answer, so accepting always REPLACES whatever was accepted
 * before (no history, no multi-accept in this slice — clearing is out of scope). The behaviour is therefore idempotent
 * by construction:
 *   - accepting the already-accepted post is a no-op re-stamp (same pointer, refreshed accepted_at /
 *     accepted_by_member_id);
 *   - accepting a different post switches the single pointer.
 *
 * Belonging guard: the post MUST belong to the topic's OWN channel. A foreign message (another topic's post, a
 * message from another channel) is rejected with a 422 — the pointer never leaves the topic's channel, so a client
 * cannot stamp an unrelated message as this topic's answer.
 *
 * The belonging check + pointer stamp + needs_rerank flag run in the operation's one transaction, so the pointer and
 * the re-rank flag move together. The audit row is recorded after commit (RecordForumAudit).
 */
#[Internal]
final readonly class PersistAcceptAnswer implements Stage
{
    public function __construct(
        private ForumTopicStoreRepository $store,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof AcceptAnswerCommand);

        $topic = $this->store->lockTopic($command->topic);
        // The locked topic, right before the write by its key: no stage after Reauthorize retargets the answer.
        $this->guard->assertInChannel($context, $topic, 'channel_id', $command->channel);

        $message = $context->get(LockedMessage::class)->snapshot;
        $previous = $topic->accepted_message_id === null ? null : (string) $topic->accepted_message_id;

        if ($previous === $message->id->value) {
            $context->markUnchanged();
            $context->put($topic);

            return;
        }

        $acceptor = $this->actors->refOf($command->acceptor);

        $this->guard->assertInChannel($context, $message, 'channel_id', $command->channel);

        $context->put($this->store->acceptAnswer(
            topic: $topic,
            messageId: $message->id->value,
            acceptorId: $acceptor,
        ));
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->acceptor,
            target: [
                'channel_id' => StoredValue::string($command->topic->getKey()),
                'topic_id' => StoredValue::string($command->topic->getKey()),
                'message_id' => $message->id->value,
                'action' => 'accept',
            ],
        ));
        $context->put(ForumEventFacts::topic('answer.accepted', $message->channel->value, [
            'topic_id' => $message->channel->value, 'accepted_message_id' => $message->id->value,
            'previous_accepted_message_id' => $previous,
        ]));
    }
}
