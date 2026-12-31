<?php

declare(strict_types=1);

namespace Flex\Outbox\Transport;

/**
 * Optional transport bridge invoked by NatsJetStreamTriggerSeam outside DB transactions.
 */
interface NatsPublishBridgeInterface
{
    public function publish(NatsRoutedMessage $message, int $budgetMs = 50): bool;
}
