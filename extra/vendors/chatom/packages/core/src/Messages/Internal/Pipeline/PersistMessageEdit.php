<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use ArrayObject;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Exceptions\PipelineViolationException;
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
final readonly class PersistMessageEdit implements Stage
{
    public function __construct(private MessageRepository $messages, private MessageViewMapper $views, private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput && $input->expectedRevision !== null);

        // The thread of a message is fixed when it is sent: no edit stage may carry it into the update.
        if (array_intersect_key($input->attributes, ['parent_id' => true, 'thread_root_id' => true]) !== []) {
            throw PipelineViolationException::because($context->operation(), 'core.persist-edit', 'changed the thread of the message; parent_id and thread_root_id are immutable');
        }

        $locked = $context->get(LockedMessageMutation::class)->context;
        $attributes = $input->attributes;

        if (array_key_exists('extra_data', $attributes)) {
            $attributes['extra_data'] = $this->preserveServerOwnedExtraData($locked->message, $attributes['extra_data']);
        }

        $result = $this->messages->transitionMessageUpdate(context: $locked, attributes: $attributes, expectedRevision: $input->expectedRevision);
        $context->put(new TransitionOutcome($result));

        if ($result->code !== MessageTransitionCode::Created || ! $result->message instanceof Message) {
            $context->markUnchanged();

            return;
        }
        $message = $result->message;
        $context->put(new PersistedMessage(SnapshotMapper::message($message->attributesToArray())));
        PendingProjections::of($context)->add(fn (): MessageMutation => new MessageMutation($this->views->map($message, $this->spaces->get($context->space()))));
        OutboxIntents::of($context)->add(event: OutboxEvent::MessageUpdated, eventId: 'message.updated:'.$input->messageId.':'.$message->revision, payload: ['id' => $input->messageId, 'channel_id' => $input->channelId, 'type' => $message->type->value, 'body' => $message->body, 'edited_at' => $message->edited_at?->format(DATE_ATOM)], topic: $input->channelId, resourceRevision: $message->revision, channelPosition: $message->position);
        PendingEvents::of($context)->add(fn (): MessageEdited => new MessageEdited(space: $context->space(), message: $this->views->map($message, $this->spaces->get($context->space()))));
    }

    /**
     * Keep server-owned `chatom` / `chatom.*` metadata keys (such as `chatom.agent.depth`) intact across edits.
     */
    private function preserveServerOwnedExtraData(?Message $message, mixed $incoming): mixed
    {
        if (! $message instanceof Message) {
            return $incoming;
        }

        $stored = $message->getAttribute('extra_data');
        $existing = $stored instanceof ArrayObject ? $stored->getArrayCopy() : (is_array($stored) ? $stored : []);
        $preserved = [];

        foreach ($existing as $key => $value) {
            if (is_string($key)) {
                $lower = strtolower($key);

                if ($lower === 'chatom' || str_starts_with($lower, 'chatom.')) {
                    $preserved[$key] = $value;
                }
            }
        }

        if ($preserved === []) {
            return $incoming;
        }

        $base = is_array($incoming) ? $incoming : [];

        return array_merge($base, $preserved);
    }
}
