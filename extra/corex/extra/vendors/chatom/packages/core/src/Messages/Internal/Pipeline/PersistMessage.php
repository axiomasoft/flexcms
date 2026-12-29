<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Events\MessageSent;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PersistMessage implements Stage
{
    public function __construct(
        private MessageRepository $messages,
        private MessageViewMapper $views,
        private SpaceDefinitions $spaces,
        private ?OperationHandles $handles = null,
        private ?ActorDirectory $actors = null,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        // ValidateReferences derives the root of every reply; a stage that rebuilt the command without it would store a
        // reply outside its thread.
        if ($data->parentId !== null && $data->threadRootId === null) {
            throw PipelineViolationException::because($context->operation(), 'core.persist-message', 'lost the thread root of a reply; rebuild the command with SendMessageInput::with()');
        }

        $channel = ($this->handles ?? resolve(OperationHandles::class))->authorized($context, $context->get(AuthorizedChannel::class))['row'];
        $message = $this->store(data: $data, channel: $channel);

        // Files reach a message only through its send command: one without files has none, so reading it back asks no provider.
        if (($data->contributions['attachments'] ?? []) === []) {
            $this->views->markFileless($message);
        }
        $context->put(new SentMessageRow($message));
        $context->put(new PersistedMessage(SnapshotMapper::message($message->attributesToArray())));
        $eventId = 'message.created:'.Values::string($message->getKey());

        // An outbound copy is shared by every receiver: a message the stream withholds (pending) is not staged for delivery.
        if (MessageVisibility::stream()->shows($message)) {
            OutboxIntents::of($context)->add(
                event: OutboxEvent::MessageCreated,
                eventId: $eventId,
                payload: [
                    'id' => Values::string($message->getKey()),
                    'channel_id' => $data->channelId,
                    'sender' => get_object_vars($context->actor()),
                    'type' => $message->type->value,
                    'body' => $message->body,
                    'client_message_id' => $message->client_message_id,
                    '__resource_revision' => Values::integer($message->revision),
                    '__channel_position' => Values::integer($message->position),
                ],
            );
        }
        PendingEvents::of($context)->add(fn (): MessageSent => new MessageSent(
            space: $context->space(),
            message: $context->has(CompletedMessage::class)
                ? $context->get(CompletedMessage::class)->message
                : $this->views->map($message, $this->spaces->get($context->space())),
            clientMessageId: $data->clientMessageId,
        ));

    }

    private function store(SendMessageInput $data, Channel $channel): Message
    {
        return $this->messages->create(
            attributes: [
                'channel_id' => $data->channelId,
                'sender_type' => ($this->actors ?? resolve(ActorDirectory::class))->refOf($data->sender)->type,
                'sender_id' => $data->sender->getChatomId(),
                'type' => $data->type,
                'content' => $data->content?->toArray(),
                'body' => $data->body,
                'status' => MessageStatus::Sent,
                'reply_to_id' => $data->replyToId,
                'parent_id' => $data->parentId,
                'thread_root_id' => $data->parentId === null ? null : $data->threadRootId,
                'client_message_id' => $data->clientMessageId,
                'silent' => $data->silent,
                'extra_data' => $data->extraData === [] ? null : ImmutableJson::object($data->extraData),
            ],
            space: $data->space,
            lockedChannel: $channel,
        );
    }
}
