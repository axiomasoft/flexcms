<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\TenantContext;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final class PushPayload
{
    public static function verify(DeliveryRecord $delivery, TenantContext $tenants): void
    {
        $p = $delivery->payload;
        foreach (['message_id', 'channel_id', 'driver', 'destination_revision'] as $field) {
            if (! is_string($p[$field] ?? null) || $p[$field] === '') {
                throw new InvalidArgumentException('PUSH_PAYLOAD_INVALID');
            }
        }

        if ($delivery->version !== 1 || ($p['version'] ?? null) !== 1 || ! is_int($p['message_position'] ?? null) || $p['message_position'] < 1
            || ($p['originating_space'] ?? null) !== $delivery->space->value
            || ($delivery->scope['originating_space'] ?? null) !== $delivery->space->value
            || ($delivery->scope['tenant_fingerprint'] ?? null) !== RelayTenant::fingerprint($tenants->current()?->value)
            || $delivery->sourceEventId !== 'message.created:'.$p['message_id']) {
            throw new InvalidArgumentException('PUSH_SCOPE_OR_PAYLOAD_INVALID');
        }
        self::actor($p['sender'] ?? null);
    }

    public static function actor(mixed $actor): ActorRef
    {
        if (! is_array($actor) || ! is_string($actor['type'] ?? null) || ! is_string($actor['id'] ?? null) || $actor['type'] === '' || $actor['id'] === '') {
            throw new InvalidArgumentException('PUSH_ACTOR_INVALID');
        }

        return ActorRef::of($actor['type'], $actor['id']);
    }
}
