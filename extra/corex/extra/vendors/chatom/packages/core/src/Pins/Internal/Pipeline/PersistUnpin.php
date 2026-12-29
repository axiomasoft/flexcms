<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Pipeline;

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Pins\Events\MessageUnpinned;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinInput;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistUnpin implements Stage
{
    public function __construct(private PinRepository $pins) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof PinInput);

        if ($context->has(TransitionOutcome::class)) {
            $context->markUnchanged();

            return;
        }
        $result = $this->pins->transitionUnpin(context: $context->get(LockedPin::class)->context);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== PinTransitionCode::Created) {
            $context->markUnchanged();

            return;
        }
        OutboxIntents::of($context)->add(event: OutboxEvent::MessageUnpinned, eventId: 'message.unpinned:'.$context->operationId(), payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId], topic: $input->channelId);
        PendingEvents::of($context)->add(fn (): MessageUnpinned => new MessageUnpinned(space: $context->space(), channel: ChannelId::from($input->channelId), message: MessageId::from($input->messageId), actor: $context->actor()));
    }
}
