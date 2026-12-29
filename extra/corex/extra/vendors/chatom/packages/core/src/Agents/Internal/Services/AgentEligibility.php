<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\ActorNotFoundException;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Members\Data\MemberView;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AgentEligibility
{
    public function __construct(private ActorDirectory $actors, private Authorizer $authorization,
        private ViewerMessageReader $messages, private MessageSnapshotReader $snapshots,
        private PluginContributions $plugins, private TenantContext $tenants) {}

    public function refusal(AgentInvocation $invocation): ?string
    {
        if ($this->tenants->current()?->value !== $invocation->tenant?->value) {
            return 'AGENT_TENANT_MISMATCH';
        }
        $definition = $this->plugins->graph()->agents[$invocation->agent->type] ?? null;

        if ($definition === null) {
            return 'AGENT_HANDLER_UNAVAILABLE';
        }

        if ($definition->handlerKey !== $invocation->handlerKey) {
            return 'AGENT_HANDLER_IDENTITY_CHANGED';
        }

        if (! in_array($invocation->handlerVersion, $definition->supportedVersions, true)) {
            return 'AGENT_INVOCATION_VERSION_UNSUPPORTED';
        }

        if ($invocation->depth + 1 > $definition->maxDepth) {
            resolve(SignalRecorder::class)->count(SignalName::AgentsLoopStopped, 1);

            return 'AGENT_RECIPIENT_UNAVAILABLE';
        }

        if ($this->actors->kindOf($invocation->agent) !== ActorKind::Agent) {
            return 'AGENT_RECIPIENT_UNAVAILABLE';
        }

        try {
            $actor = $this->actors->resolve($invocation->agent);
        } catch (ActorNotFoundException) {
            return 'AGENT_RECIPIENT_UNAVAILABLE';
        }

        if (! $actor instanceof Agent || $actor->handlerKey() !== $invocation->handlerKey) {
            return 'AGENT_HANDLER_IDENTITY_CHANGED';
        }

        if (! $this->authorization->memberOf($invocation->channel, $invocation->agent, $invocation->space) instanceof MemberView) {
            return 'AGENT_MEMBERSHIP_REVOKED';
        }
        $message = $this->snapshots->find($invocation->space, $invocation->message->id);

        if (! $message instanceof MessageSnapshot || $message->channel->value !== $invocation->channel->value || $message->status->isHiddenFromStream()) {
            return 'AGENT_TRIGGER_NOT_VISIBLE';
        }
        $visibility = $this->messages->visibilityOf($invocation->space, $invocation->agent,
            [new MessageReferenceId($invocation->channel, $invocation->message->id)]);

        return ($visibility[$invocation->message->id->value] ?? null) === MessageReadVisibility::Visible ? null : 'AGENT_TRIGGER_NOT_VISIBLE';
    }
}
