<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Contracts;

/**
 * Immutable receipt returned after an event has been durably persisted in the outbox.
 */
final readonly class OutboxPublishReceipt
{
    /**
     * @param  list<string>  $consumers
     */
    public function __construct(
        public string $eventId,
        public string $createdAtRaw,
        public int $occurredAtMs,
        public bool $signaled,
        public array $consumers = [],
    ) {}

    public function withSignaled(bool $signaled): self
    {
        return new self(
            $this->eventId,
            $this->createdAtRaw,
            $this->occurredAtMs,
            $signaled,
            $this->consumers,
        );
    }
}
