<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Contracts;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Outbox\Classic\ClassicOutboxEvent;

/**
 * Outbox event consumer executed outside any database transaction inside the event's ExecutionContext.
 */
interface OutboxEventConsumer
{
    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void;
}
