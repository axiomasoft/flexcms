<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Messages\Contracts\Messages;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AgentDelivery implements DeliveryHandler
{
    public function __construct(private DeliveryClaim $claim, private DeliveryLeases $leases,
        private AgentEligibility $eligibility, private PluginContributions $plugins, private Container $container,
        private SpaceTransactions $transactions, private SpaceDefinitions $spaces, private Messages $messages,
        private RelayTenant $tenants) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $invocation = InvocationPayload::decode($delivery->payload);

        if ($delivery !== $this->claim->record || $delivery->key !== 'core.agent' || $delivery->version !== $invocation->handlerVersion
            || $invocation->space->value !== $delivery->space->value || InvocationPayload::destination($invocation) !== $delivery->destinationKey
            || $invocation->handlerKey !== ($delivery->payload['destination_revision'] ?? null)) {
            return DeliveryResult::permanentFailure('AGENT_INVOCATION_IDENTITY_INVALID');
        }
        $reason = $this->eligibility->refusal($invocation);

        if ($reason !== null) {
            return $this->refused($reason);
        }
        $definition = $this->plugins->graph()->agents[$invocation->agent->type];
        $handler = Values::makeAs($this->container, $definition->handler, DurableAgentHandler::class);

        if (! $this->leases->beforeSend($this->claim)) {
            return DeliveryResult::cancelled('AGENT_INVOCATION_LEASE_LOST');
        }

        // Constructors may perform host work; recheck authorization immediately before external execution.
        if (($reason = $this->eligibility->refusal($invocation)) !== null) {
            return $this->refused($reason);
        }
        $guard = new AgentReplyGuard($this->claim, $invocation, $this->transactions, $this->spaces, $this->eligibility, $this->tenants);

        try {
            $handler->handle($invocation, new TransactionalAgentReply($invocation, $guard, $this->transactions, $this->spaces, $this->messages));
        } catch (AgentReplyException $error) {
            return $this->refused($error->reason);
        }

        return DeliveryResult::succeeded();
    }

    private function refused(string $reason): DeliveryResult
    {
        return in_array($reason, ['AGENT_MEMBERSHIP_REVOKED', 'AGENT_TRIGGER_NOT_VISIBLE', 'AGENT_RECIPIENT_UNAVAILABLE', 'AGENT_HANDLER_IDENTITY_CHANGED'], true)
            ? DeliveryResult::cancelled($reason) : DeliveryResult::permanentFailure($reason);
    }
}
