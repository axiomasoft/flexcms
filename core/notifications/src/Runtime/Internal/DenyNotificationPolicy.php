<?php

declare(strict_types=1);

namespace Flex\Notifications\Runtime\Internal;

use Flex\Notifications\Inbox\Contracts\NotificationPolicy;
use Flex\Notifications\Inbox\Data\NotificationAction;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationSubject;
use Packman\Attributes\Internal;

#[Internal]
final class DenyNotificationPolicy implements NotificationPolicy
{
    public function allows(NotificationContext $context, NotificationAction $action, NotificationSubject $subject): bool
    {
        return false;
    }
}
