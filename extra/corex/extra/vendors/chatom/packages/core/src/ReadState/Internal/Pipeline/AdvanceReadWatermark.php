<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Pipeline;

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\ReadState\Events\MessagesRead;
use Chatom\ReadState\Internal\Data\MarkReadInput;
use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
use Chatom\ReadState\Pipeline\ReadMutation;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AdvanceReadWatermark implements Stage
{
    public function __construct(private ChannelRepository $channels, private MessageRepository $messages) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MarkReadInput);
        $member = $context->get(LockedReader::class)->member;
        $target = $member instanceof ChannelMember
            ? ($input->upToMessageId !== null
                ? $this->messages->find(id: $input->upToMessageId, space: $input->space)
                : $this->messages->latestInChannel(channelId: $input->channelId, space: $input->space))
            : null;

        // The target as committed now: a plain read may answer from a snapshot older than the seat lock and miss a
        // hide or delete committed since, and the watermark would then point at, and announce, a withheld message.
        if ($target instanceof Message) {
            $target = $this->messages->lockCurrent($target, shared: true);
        }
        $position = $target instanceof Message ? $target->getAttribute('position') : null;
        $result = $member instanceof ChannelMember && $target instanceof Message
            && $position !== null
            && MessageVisibility::stream()->shows($target)
            && Values::string($target->getAttribute('channel_id')) === $input->channelId
            ? $this->channels->advanceReadWatermark(member: $member, targetPosition: Values::integer($position), lastReadMessageId: Values::string($target->getKey()), readAt: now(), space: $input->space)
            : ReadWatermarkAdvanceResult::rejected();
        $context->put(new TransitionOutcome($result));

        if (! $result->code->emitsFact() || $result->lastReadMessageId === null) {
            $context->markUnchanged();

            return;
        }
        PendingProjections::of($context)->add(fn (): ReadMutation => new ReadMutation($input->channelId, (string) $input->reader->getChatomId(), $result->lastReadMessageId));
        OutboxIntents::of($context)->add(event: OutboxEvent::MessageRead, eventId: 'message.read:'.$context->operationId(), payload: ['channel_id' => $input->channelId, 'last_read_message_id' => $result->lastReadMessageId, 'reader' => get_object_vars($context->actor())], topic: $input->channelId);
        PendingEvents::of($context)->add(fn (): MessagesRead => new MessagesRead(space: $context->space(), channel: ChannelId::from($input->channelId), reader: $context->actor(), lastRead: MessageId::from($result->lastReadMessageId)));
    }
}
