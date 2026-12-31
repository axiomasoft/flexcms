<?php

declare(strict_types=1);

namespace Flex\Outbox\Contracts;

/**
 * Outbox consumer handler executed by FencedConsumer outside database transactions.
 */
interface ConsumerHandlerInterface
{
    public function consumerName(): string;

    public function handle(ConsumedDelivery $delivery): void;
}
