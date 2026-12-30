<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Preferences\Contracts;

use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use FlexCMS\Notifications\Preferences\Data\NotificationPreference;
use FlexCMS\Notifications\Preferences\Data\PreferenceInput;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PreferenceRepository
{
    public function get(NotificationContext $context, string $eventType): NotificationPreference;

    public function set(NotificationContext $context, PreferenceInput $input): NotificationPreference;
}
