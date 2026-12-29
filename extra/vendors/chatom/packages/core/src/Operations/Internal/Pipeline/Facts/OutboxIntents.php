<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Facts;

use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Enums\OutboxEvent;
use Packman\Attributes\Internal;

/**
 * Outbox intents an operation's Persist/Project stages produced; written by core.record-outbox.
 * Mutable collector (one per run): stages call OutboxIntents::of($context)->add(...).
 */
#[Internal]
final class OutboxIntents
{
    /** The run's collector, created on first use. */
    public static function of(OperationContext $context): self
    {
        if (! $context->has(self::class)) {
            $context->put(new self);
        }

        return $context->get(self::class);
    }

    /** @var list<array{event: OutboxEvent, eventId: string, payload: array<string, mixed>, topic: ?string, resourceRevision: ?int, channelPosition: ?int}> */
    private array $intents = [];

    /** @param  array<string, mixed>  $payload */
    public function add(OutboxEvent $event, string $eventId, array $payload, ?string $topic = null, ?int $resourceRevision = null, ?int $channelPosition = null): void
    {
        $this->intents[] = ['event' => $event, 'eventId' => $eventId, 'payload' => $payload, 'topic' => $topic, 'resourceRevision' => $resourceRevision, 'channelPosition' => $channelPosition];
    }

    /** @return list<array{event: OutboxEvent, eventId: string, payload: array<string, mixed>, topic: ?string, resourceRevision: ?int, channelPosition: ?int}> */
    public function all(): array
    {
        return $this->intents;
    }
}
