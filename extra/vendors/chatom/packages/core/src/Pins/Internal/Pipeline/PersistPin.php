<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Pipeline;

use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Pins\Events\MessagePinned;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinInput;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Internal\Views\PinViewMapper;
use Chatom\Pins\Models\Pin;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistPin implements Stage
{
    public function __construct(private PinRepository $pins, private PinViewMapper $views) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof PinInput);

        if ($context->has(TransitionOutcome::class)) {
            $context->markUnchanged();

            return;
        }
        $result = $this->pins->transitionPin(context: $context->get(LockedPin::class)->context);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== PinTransitionCode::Created || ! $result->pin instanceof Pin) {
            $context->markUnchanged();

            return;
        }
        OutboxIntents::of($context)->add(event: OutboxEvent::MessagePinned, eventId: 'message.pinned:'.Values::string($result->pin->getKey()), payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId, 'pinned_by' => get_object_vars($context->actor())], topic: $input->channelId);
        PendingEvents::of($context)->add(fn (): MessagePinned => new MessagePinned(space: $context->space(), pin: $this->views->map($result->pin)));
    }
}
