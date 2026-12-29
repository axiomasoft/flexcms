<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Data\PushSettings;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CapturePushDispatchPolicy implements Stage
{
    public function __construct(private PushSettings $settings, private DriverSettings $drivers, private SpaceDefinitions $spaces, private ChatManager $manager) {}

    public function handle(OperationContext $context): void
    {
        $key = $this->spaces->get($context->space())->driverOverride('push') ?? $this->drivers->push;
        $driver = $this->manager->pushDriver($key);

        $enabled = ! $driver instanceof NullPushDriver;
        $ready = true;

        if ($enabled) {
            // Reuse the already locked seat's selected columns; no new schema or roster query.
            $seat = resolve(OperationHandles::class)->channel($context, $context->get(LockedChannel::class))['member'];
            $ready = $seat !== null && array_key_exists('notification_join_position', $seat->getAttributes());
        }
        $context->put(new PushDispatchPolicy($this->settings->deliveryMode, $key, $this->settings->revision($key), $enabled, $ready));
    }
}
