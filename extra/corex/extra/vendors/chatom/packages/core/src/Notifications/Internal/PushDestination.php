<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Data\PushSettings;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PushDestination
{
    public function __construct(private PushSettings $settings, private DriverSettings $drivers, private SpaceDefinitions $spaces, private ChatManager $manager) {}

    /** Mode intentionally does not participate: committed durable rows remain owed during migration mode. */
    public function compatible(DeliveryRecord $delivery): bool
    {
        $key = $this->spaces->get($delivery->space)->driverOverride('push') ?? $this->drivers->push;

        return $key !== 'null' && $key === ($delivery->payload['driver'] ?? null)
            && $this->settings->revision($key) === ($delivery->payload['destination_revision'] ?? null);
    }

    public function driver(string $key): ?PushDriver
    {
        $driver = $this->manager->pushDriver($key);

        return $driver instanceof NullPushDriver ? null : $driver;
    }
}
