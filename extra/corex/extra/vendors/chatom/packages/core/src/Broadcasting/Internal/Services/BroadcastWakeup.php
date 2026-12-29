<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\ChatManager;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\Internal\DeliveryTimeout;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Internal;

#[Internal]
final readonly class BroadcastWakeup
{
    public function __construct(private SpaceTransactions $transactions, private DeliveryRelay $relay,
        private ChatManager $manager, private SpaceDefinitions $spaces) {}

    public function wake(SpaceId $space): void
    {
        if (DeliveryTimeout::isAvailable()
            && ! $this->manager->broadcastDriver($this->spaces->get($space)->driverOverride('broadcast')) instanceof NullBroadcastDriver
            && $this->transactions->connection($space)->transactionLevel() === 0) {
            $this->relay->processSpace($space, 100);
        }
    }
}
