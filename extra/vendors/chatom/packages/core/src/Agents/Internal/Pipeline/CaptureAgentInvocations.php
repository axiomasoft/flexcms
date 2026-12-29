<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Data\AgentMessageSnapshot;
use Chatom\Agents\Internal\Services\AgentEligibility;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Agents\Internal\Services\InvocationPayload;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Selected recipients and trigger input commit with message.send; no execution or queue dependency. */
#[Internal]
final readonly class CaptureAgentInvocations
{
    public function __construct(private PluginContributions $plugins, private ChannelRepository $channels,
        private ActorDirectory $actors, private Container $container, private TenantContext $tenants,
        private DeliveryWriter $deliveries, private AgentEligibility $eligibility,
        private AgentInvocationFactory $invocations, private SignalRecorder $signals) {}

    public function record(OperationContext $context): void
    {
        $definitions = $this->plugins->graph()->agents;

        if ($definitions === [] || $context->operation() !== 'message.send' || ! $context->has(CompletedMessage::class) || ! $context->has(OutboxIntents::class)) {
            return;
        }
        $message = $context->get(CompletedMessage::class)->message;

        if ($message->status->isHiddenFromStream()) {
            return;
        }
        $source = null;
        foreach ($context->get(OutboxIntents::class)->all() as $intent) {
            if ($intent['event'] === OutboxEvent::MessageCreated) {
                $source = DeliverySource::event($intent['eventId']);

                break;
            }
        }

        if (! $source instanceof DeliverySource) {
            return;
        }
        $depth = $context->origin() === ActorKind::Agent ? ($message->extraData['chatom.agent.depth'] ?? 0) : 0;
        $depth = is_int($depth) && $depth >= 0 ? $depth : 0;
        $agentTypes = array_keys($definitions);
        $cursor = null;
        $tenant = $this->tenants->current();
        $messageSnapshot = new AgentMessageSnapshot($message->id, $message->sender, $message->content, $message->position, $message->revision);
        do {
            $members = $this->channels->paginateMembersByActorTypes($message->channel->value, $agentTypes, $cursor, 100, $context->space()->value);
            $eligibleRefs = [];
            foreach ($members->items() as $member) {
                $agent = ActorRef::of(Values::string($member->getAttribute('actor_type')), Values::string($member->getAttribute('actor_id')));
                $definition = $definitions[$agent->type] ?? null;

                if ($definition === null) {
                    continue;
                }

                if ($depth + 1 > $definition->maxDepth) {
                    $this->signals->count(SignalName::AgentsLoopStopped, 1);

                    continue;
                }

                if ($context->origin() === ActorKind::Agent && ! in_array($message->sender->type, $definition->allowedAgentOrigins, true)) {
                    continue;
                }

                $eligibleRefs[] = $agent;
            }

            $refsByType = [];
            foreach ($eligibleRefs as $agent) {
                $refsByType[$agent->type][] = $agent;
            }

            $resolvedActors = [];
            foreach ($refsByType as $typedRefs) {
                try {
                    $resolvedActors += $this->actors->resolveMany($typedRefs);
                } catch (UnknownActorTypeException) {
                    continue;
                }
            }

            foreach ($eligibleRefs as $agent) {
                $actor = $resolvedActors[(string) $agent] ?? null;
                $definition = $definitions[$agent->type];

                if (! $actor instanceof Agent || $actor->handlerKey() !== $definition->handlerKey) {
                    continue;
                }
                $trigger = $this->invocations->bind(new AgentTrigger($context->space(), $message->channel, $message, $agent, $context->channelType() ?? 'messaging', $depth), $actor->handlerKey());
                $policy = Values::makeAs($this->container, $definition->trigger, TriggerPolicy::class);
                $invocation = new AgentInvocation($tenant, $context->space(), $message->channel,
                    $messageSnapshot,
                    $agent, $actor->handlerKey(), $definition->version, $trigger->invocationKey(), $trigger->channelType, $depth);

                if ($policy->shouldTrigger($trigger) && $this->eligibility->refusal($invocation) === null) {
                    $this->deliveries->stage($context->space(), $source, 'core.agent', InvocationPayload::destination($invocation), InvocationPayload::encode($invocation));
                }
            }
            $cursor = $members->nextCursor()?->encode();
        } while ($cursor !== null);
    }
}
