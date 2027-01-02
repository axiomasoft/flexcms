<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Data;

use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use InvalidArgumentException;

/**
 * Immutable descriptor for a subscribed outbox event consumer.
 */
final readonly class EventConsumerDescriptor
{
    /**
     * @param  class-string  $handler  An {@see OutboxEventConsumer}, or a class with a typed `handle()` when `$payload` is set.
     * @param  class-string|null  $payload
     */
    public function __construct(
        public string $module,
        public string $consumer,
        public string $event,
        public int $version,
        public string $handler,
        public ?string $payload = null,
    ) {
        if ($module === '') {
            throw new InvalidArgumentException('EventConsumerDescriptor module must be non-empty.');
        }
        if ($consumer === '' || strlen($consumer) > 128) {
            throw new InvalidArgumentException('EventConsumerDescriptor consumer must be 1..128 bytes.');
        }
        if ($event === '') {
            throw new InvalidArgumentException('EventConsumerDescriptor event must be non-empty.');
        }
        if ($event === '*' ? $version !== 0 : $version < 1) {
            throw new InvalidArgumentException('EventConsumerDescriptor version must be >= 1 (or 0 for wildcard "*").');
        }
    }
}
