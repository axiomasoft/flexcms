<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageTransitionResult;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Outbox\Enums\OutboxEvent;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class OperationMessageTransitions implements MessageTransitions
{
    public function __construct(private OperationHandles $handles, private TransactionEpochs $epochs, private MessageRepository $messages) {}

    public function lock(OperationContext $context, LockedChannel $channel, MessageId $message): LockedMessage
    {
        return $this->handles->lockMessage($context, $channel, $message);
    }

    public function transition(OperationContext $context, AuthorizedChannel $channel, LockedMessage $locked, TransitionMessageStatus $command): MessageTransitionResult
    {
        $this->epochs->assertOperation($context, [Phase::Persist]);
        $authority = $this->handles->authorized($context, $channel, $locked);
        $entry = $this->handles->message($context, $locked);

        if ($command->messageId->value !== $locked->snapshot->id->value
            || $channel->action !== ChannelAction::DeleteAnyMessage || $channel->intent !== ChannelAccessIntent::Write) {
            throw new LogicException('Status transition requires the exact message and authorized moderation write action.');
        }
        $row = $this->messages->lockCurrent($entry['row']);

        if (! $row instanceof Message || $row->trashed() || (string) $row->channel_id !== $channel->snapshot->id->value) {
            throw MessageTransitionException::fromOutcome('invalid_intent', 'Message is unavailable.');
        }
        $before = SnapshotMapper::message($row->attributesToArray());

        if ($before->revision !== $command->expectedRevision) {
            throw MessageTransitionException::fromOutcome('stale_revision', 'Message revision changed.');
        }
        $target = $command->targetStatus;

        if ($target !== MessageStatus::Hidden && $before->status !== MessageStatus::Hidden) {
            throw MessageTransitionException::fromOutcome('invalid_intent', 'Unsupported message status transition.');
        }
        $result = $this->messages->transitionMessageUpdate(new MessageTransitionContext($authority['row'], $row, $context->space()->value), ['status' => $target->value], $command->expectedRevision);

        if (! $result->message instanceof Message) {
            throw MessageTransitionException::fromOutcome($result->code->value, 'Message transition was rejected.');
        }
        $after = SnapshotMapper::message($result->message->attributesToArray());
        $changed = $after->revision !== $before->revision;

        if ($changed && ($target === MessageStatus::Hidden ? ! $before->status->isHiddenFromStream() : ! $target->isHiddenFromStream())) {
            $event = $target === MessageStatus::Hidden ? OutboxEvent::MessageHidden : OutboxEvent::MessageRestored;
            OutboxIntents::of($context)->add($event, $event->value.':'.$after->id->value.':'.$after->revision, [
                'id' => $after->id->value, 'channel_id' => $after->channel->value, 'status' => $target->value,
                'event_id' => $event->value.':'.$after->id->value.':'.$after->revision,
            ], $after->channel->value, $after->revision, $after->position);
        }

        return new MessageTransitionResult($changed, $before->status, $after->status, $after, $after->revision, $after->position);
    }
}
