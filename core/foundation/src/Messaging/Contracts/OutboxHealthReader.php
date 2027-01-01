<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Contracts;

/**
 * Read-only health inspection contract over durable outbox storage.
 */
interface OutboxHealthReader
{
    public function failedEventCount(): int;
}
