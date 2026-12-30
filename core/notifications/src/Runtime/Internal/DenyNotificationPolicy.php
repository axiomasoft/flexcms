<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Notifications\Inbox\Contracts\NotificationPolicy;
use FlexCMS\Notifications\Inbox\Data\NotificationAction;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use FlexCMS\Notifications\Inbox\Data\NotificationSubject;
use Packman\Attributes\Internal;

#[Internal]
final class DenyNotificationPolicy implements NotificationPolicy
{
    public function allows(NotificationContext $context, NotificationAction $action, NotificationSubject $subject): bool
    {
        return false;
    }
}
