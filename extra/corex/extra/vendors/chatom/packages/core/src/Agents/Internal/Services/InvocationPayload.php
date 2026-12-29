<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Data\AgentMessageSnapshot;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final class InvocationPayload
{
    public static function destination(AgentInvocation $invocation): string
    {
        return $invocation->agent->type.':'.$invocation->invocationKey;
    }

    /** @return array<string, mixed> */
    public static function encode(AgentInvocation $invocation): array
    {
        return [
            'version' => $invocation->handlerVersion, 'destination_revision' => $invocation->handlerKey, 'audience_policy' => 'agent.current-member-visible.v1',
            'tenant' => $invocation->tenant?->value, 'space' => $invocation->space->value,
            'channel' => $invocation->channel->value, 'channel_type' => $invocation->channelType,
            'agent' => get_object_vars($invocation->agent), 'handler_key' => $invocation->handlerKey,
            'handler_version' => $invocation->handlerVersion, 'invocation_key' => $invocation->invocationKey, 'depth' => $invocation->depth,
            'message' => ['id' => $invocation->message->id->value, 'sender' => get_object_vars($invocation->message->sender),
                'content' => $invocation->message->content->toArray(), 'position' => $invocation->message->position, 'revision' => $invocation->message->revision],
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function decode(array $payload): AgentInvocation
    {
        $message = Values::record($payload['message'] ?? null);
        $sender = Values::record($message['sender'] ?? null);
        $agent = Values::record($payload['agent'] ?? null);

        return new AgentInvocation(
            ($payload['tenant'] ?? null) === null ? null : TenantKey::from(Values::string($payload['tenant'])),
            SpaceId::from(Values::string($payload['space'] ?? null)), ChannelId::from(Values::string($payload['channel'] ?? null)),
            new AgentMessageSnapshot(MessageId::from(Values::string($message['id'] ?? null)),
                ActorRef::of(Values::string($sender['type'] ?? null), Values::string($sender['id'] ?? null)),
                MessageDocument::fromArray(Values::record($message['content'] ?? null)), Values::integer($message['position'] ?? null), Values::integer($message['revision'] ?? null)),
            ActorRef::of(Values::string($agent['type'] ?? null), Values::string($agent['id'] ?? null)),
            Values::string($payload['handler_key'] ?? null), Values::integer($payload['handler_version'] ?? null),
            Values::string($payload['invocation_key'] ?? null), Values::string($payload['channel_type'] ?? null), Values::integer($payload['depth'] ?? null),
        );
    }
}
