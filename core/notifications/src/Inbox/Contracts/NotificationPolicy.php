<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Inbox\Contracts;

use FlexCMS\Notifications\Inbox\Data\NotificationAction;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use FlexCMS\Notifications\Inbox\Data\NotificationSubject;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NotificationPolicy
{
    public function allows(NotificationContext $context, NotificationAction $action, NotificationSubject $subject): bool;
}
