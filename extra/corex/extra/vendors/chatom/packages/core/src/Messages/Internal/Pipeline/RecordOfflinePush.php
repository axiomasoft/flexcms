<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Notifications\Internal\PushDispatchPolicy;
use Chatom\Notifications\Internal\PushIdentity;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RecordOfflinePush implements Stage
{
    public function __construct(private DeliveryWriter $deliveries) {}

    public function handle(OperationContext $context): void
    {
        $policy = $context->get(PushDispatchPolicy::class);
        $message = $context->get(CompletedMessage::class)->message;

        if (! $policy->enabled || $message->silent || $message->status->isHiddenFromStream()) {
            return;
        }

        if (! $policy->memberSchemaReady) {
            throw new LogicException('DOC-PUSH-NOT-READY');
        }
        $this->deliveries->stage($context->space(), DeliverySource::event('message.created:'.$message->id->value), 'core.push.fanout', PushIdentity::parent($message->channel->value, $policy->driverKey), [
            'version' => 1, 'destination_revision' => $policy->destinationRevision, 'audience_policy' => 'core.push.membership-position.v1',
            'message_id' => $message->id->value, 'channel_id' => $message->channel->value, 'message_position' => $message->position,
            'sender' => ['type' => $message->sender->type, 'id' => $message->sender->id],
            'driver' => $policy->driverKey, 'originating_space' => $context->space()->value,
        ]);
    }
}
