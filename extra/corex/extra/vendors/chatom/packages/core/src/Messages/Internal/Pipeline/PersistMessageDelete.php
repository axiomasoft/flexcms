<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistMessageDelete implements Stage
{
    public function __construct(private MessageRepository $messages, private MessageViewMapper $views, private SpaceDefinitions $spaces, private ActorDirectory $actors) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof DeleteMessageInput);
        $locked = $context->get(LockedMessageMutation::class)->context;
        $selfOnly = $input->scope === DeleteScope::SelfOnly;
        $result = $selfOnly
            ? resolve(MessageHides::class)->hide($context->space(), $locked->message, $this->actors->refOf($input->actor), $input->expectedRevision)
            : $this->messages->transitionMessageDelete($locked, $input->expectedRevision);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== MessageTransitionCode::Created || ! $result->message instanceof Message) {
            $context->markUnchanged();

            return;
        }
        PendingProjections::of($context)->add(fn (): MessageMutation => new MessageMutation($this->views->map($result->message, $this->spaces->get($context->space())), $input->scope));
        $context->put(new PersistedMessage(SnapshotMapper::message($result->message->attributesToArray())));
        OutboxIntents::of($context)->add(event: OutboxEvent::MessageDeleted,
            eventId: $selfOnly ? 'message.deleted:'.$context->operationId() : 'message.deleted:'.$input->messageId.':'.($input->expectedRevision + 1),
            payload: ['id' => $input->messageId, 'channel_id' => $input->channelId, 'scope' => $input->scope->value],
            topic: $input->channelId, resourceRevision: $result->message->revision, channelPosition: $locked->message?->position);
        PendingEvents::of($context)->add(fn (): MessageDeleted => new MessageDeleted(space: $context->space(), message: $this->views->map($result->message, $this->spaces->get($context->space())), actor: $this->actors->refOf($input->actor), scope: $input->scope));
    }
}
