<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class BroadcastDelivery implements DeliveryHandler
{
    public function __construct(private ChatManager $manager, private SpaceDefinitions $spaces,
        private DriverSettings $drivers, private BroadcastPrivacy $privacy, private PayloadBudget $budget,
        private DeliveryClaim $claim, private DeliveryLeases $leases) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        $payload = $delivery->payload;
        $driverName = $this->spaces->get($delivery->space)->driverOverride('broadcast') ?? $this->drivers->broadcast;

        if ($driverName !== ($payload['driver'] ?? null)) {
            return DeliveryResult::permanentFailure('BROADCAST_DESTINATION_CHANGED');
        }
        $driver = $this->manager->broadcastDriver($driverName);

        if ($driver instanceof NullBroadcastDriver) {
            return DeliveryResult::permanentFailure('BROADCAST_DESTINATION_DISABLED');
        }

        if (! $this->privacy->allows($delivery->space, $payload)) {
            return DeliveryResult::cancelled('BROADCAST_VISIBILITY_NARROWED');
        }
        $envelope = Values::record($payload['envelope'] ?? null);
        $this->budget->report($envelope);
        $type = Values::string($envelope['type'] ?? null);
        $recipient = $payload['recipient'] ?? null;

        if (! $this->leases->beforeSend($this->claim)) {
            return DeliveryResult::cancelled('BROADCAST_LEASE_OR_CANCELLATION_CHANGED');
        }

        if ($recipient === null) {
            // Private channel transports own current recipient authorization, as before.
            $driver->toChannel($delivery->space, Values::string($payload['channel_id'] ?? null), $type, $envelope);
        } else {
            $recipient = Values::record($recipient);
            $driver->toUser(ActorRef::of(Values::string($recipient['type'] ?? null), Values::string($recipient['id'] ?? null)), $type, $envelope);
        }

        return DeliveryResult::succeeded();
    }
}
