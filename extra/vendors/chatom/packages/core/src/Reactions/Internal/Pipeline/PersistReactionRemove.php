<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Pipeline;

use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Reactions\Events\ReactionRemoved;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionInput;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Pipeline\ReactionMutation;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistReactionRemove implements Stage
{
    public function __construct(private ReactionRepository $reactions) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ReactionInput);

        if ($context->has(TransitionOutcome::class)) {
            $context->markUnchanged();

            return;
        }
        $locked = $context->get(LockedReaction::class)->context;
        $result = $this->reactions->transitionReactionRemove(context: $locked);
        $context->put(new TransitionOutcome($result));

        if ($result->code->writesState()) {
            $this->reactions->projectReactionSummary(context: $locked);
        }

        if ($result->code !== ReactionTransitionCode::Created) {
            $context->markUnchanged();

            return;
        }
        PendingProjections::of($context)->add(fn (): ReactionMutation => new ReactionMutation($input->channelId, $input->messageId, (string) $input->actor->getChatomId(), $input->emoji));
        OutboxIntents::of($context)->add(event: OutboxEvent::ReactionRemoved, eventId: 'reaction.removed:'.$context->operationId(), payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId, 'emoji' => $input->emoji, 'reactor' => get_object_vars($context->actor())], topic: $input->channelId);
        PendingEvents::of($context)->add(fn (): ReactionRemoved => new ReactionRemoved(space: $context->space(), channel: ChannelId::from($input->channelId), message: MessageId::from($input->messageId), actor: $context->actor(), emoji: $input->emoji));
    }
}
