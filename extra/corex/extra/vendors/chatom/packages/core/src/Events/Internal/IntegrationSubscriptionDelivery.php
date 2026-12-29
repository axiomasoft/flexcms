<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventDelivery;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\EventId;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class IntegrationSubscriptionDelivery implements DeliveryHandler
{
    public function __construct(private PluginContributions $plugins, private EventFamilyRegistry $families,
        private EventAuthorization $authorization, private Container $container) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $subscription = $this->plugins->graph()->eventSubscriptions[$delivery->key] ?? null;
        $event = Values::record($delivery->payload['event'] ?? []);
        $metadata = Values::record($event['__integration'] ?? []);
        $envelope = Values::record($event['envelope'] ?? []);
        $familyKey = $metadata['family'] ?? null;
        $family = is_string($familyKey) ? $this->families->findFamily($familyKey) : null;
        $channel = $metadata['channel_id'] ?? null;
        $eventId = $envelope['id'] ?? null;

        if ($subscription === null || ! $family instanceof EventFamily || ! in_array($family->family, $subscription->families, true)
            || ($channel !== null && ! is_string($channel)) || ! is_string($eventId)
            || $subscription->recipientPolicy !== $family->recipientPolicy
            || ($metadata['policy'] ?? null) !== $subscription->recipientPolicy->value
            || ! $this->authorization->scope($delivery->space, $metadata)
            || ($envelope['chatomspace'] ?? null) !== $delivery->space->value
            || ($envelope['id'] ?? null) !== $delivery->sourceEventId
            || ($envelope['type'] ?? null) !== $family->type() || ($envelope['dataschema'] ?? null) !== $family->dataschema()) {
            return DeliveryResult::cancelled('INTEGRATION_EVENT_SCOPE_OR_POLICY_CHANGED');
        }
        EventSchema::validate($this->plugins->graph()->eventSchemas[$family->family], Values::record($envelope['data'] ?? null));

        if ($family->audience === EventAudience::Shared && ! $this->authorization->sharedVisible($delivery->space, $channel, $envelope, $family)) {
            return DeliveryResult::cancelled('INTEGRATION_EVENT_VISIBILITY_NARROWED');
        }

        if ($subscription->recipientPolicy === EventRecipientPolicy::Actor) {
            $actor = Values::record($metadata['actor'] ?? null);
            $recipients = [ActorRef::of(Values::string($actor['type'] ?? null), Values::string($actor['id'] ?? null))];
        } else {
            if ($channel === null) {
                return DeliveryResult::cancelled('INTEGRATION_EVENT_SCOPE_OR_POLICY_CHANGED');
            }
            $recipients = $this->authorization->roster($delivery->space, $channel);
        }
        $handler = Values::make($this->container, $subscription->handler);
        $sent = false;
        foreach ($recipients as $recipient) {
            if ($family->audience === EventAudience::Shared && ! $this->authorization->sharedVisible($delivery->space, $channel, $envelope, $family)) {
                return DeliveryResult::cancelled('INTEGRATION_EVENT_VISIBILITY_NARROWED');
            }

            // Construction or a preceding send may change grants or tenancy.
            if (! $this->authorization->recipient($delivery->space, $metadata, $recipient)) {
                continue;
            }
            $result = $handler->deliver(new EventDelivery(new EventId($eventId), $delivery->space, $recipient,
                $delivery->idempotencyKey.':'.hash('sha256', (string) $recipient), $envelope));

            if ($result->outcome !== DeliveryOutcome::Succeeded) {
                return $result;
            }
            $sent = true;
        }

        return $sent ? DeliveryResult::succeeded() : DeliveryResult::cancelled('INTEGRATION_EVENT_NO_AUTHORIZED_RECIPIENT');
    }
}
