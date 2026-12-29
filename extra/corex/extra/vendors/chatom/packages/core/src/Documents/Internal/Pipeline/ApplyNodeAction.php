<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Events\ExtensionUpdated;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Pipeline\NodeMutation;
use Chatom\Messages\Data\MessageId;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ApplyNodeAction implements Stage
{
    public function __construct(private NodeActions $nodes) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        $node = $context->get(LockedNodeAction::class)->node;
        $result = $this->nodes->applyOwned($context);
        $state = $result->responseState;
        $data = $result->sharedData;
        $viewer = $result->viewerState;
        $changed = $result->changed;
        $context->put(new NodeActionOutcome(state: $state, data: $data, version: $node->version));

        if (! $changed) {
            $context->markUnchanged();

            return;
        }
        OutboxIntents::of($context)->add(event: OutboxEvent::ExtensionUpdated, eventId: 'extension.updated:'.$context->operationId(), payload: ['message_id' => $input->messageId, 'channel_id' => $input->channelId, 'instance_id' => $input->instanceId, 'type' => $node->definition->slug, 'version' => $node->version, 'data' => $data, 'actor' => get_object_vars($context->actor()), 'idempotency_key' => $input->idempotencyKey], topic: $input->channelId);
        PendingProjections::of($context)->add(fn (): NodeMutation => new NodeMutation($input->channelId, $input->messageId, $input->instanceId, $node->definition->slug, $node->version, $data, (string) $input->actor->getChatomId(), $input->idempotencyKey, $viewer));
        PendingEvents::of($context)->add(fn (): ExtensionUpdated => new ExtensionUpdated(space: $context->space(), channel: ChannelId::from($input->channelId), message: MessageId::from($input->messageId), instanceId: $input->instanceId, type: $node->definition->slug, version: $node->version, data: $data, actor: $context->actor(), idempotencyKey: $input->idempotencyKey, viewerState: $viewer));
    }
}
