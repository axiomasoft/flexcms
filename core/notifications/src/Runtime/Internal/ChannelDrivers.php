<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Notifications\Delivery\Contracts\NotificationChannelDriver;
use FlexCMS\Notifications\Inbox\Exceptions\NotificationOperationConflict;
use Packman\Attributes\Internal;

#[Internal]
final class ChannelDrivers
{
    /** @var array<string, NotificationChannelDriver> */
    private array $drivers = [];

    /** @param iterable<NotificationChannelDriver> $drivers */
    public function __construct(iterable $drivers)
    {
        foreach ($drivers as $driver) {
            $key = $driver->descriptor()->key;

            if ($key === '' || isset($this->drivers[$key])) {
                throw new NotificationOperationConflict("Notification channel [{$key}] is not uniquely registered.");
            }

            $this->drivers[$key] = $driver;
        }
    }

    public function find(string $channel): ?NotificationChannelDriver
    {
        return $this->drivers[$channel] ?? null;
    }
}
