<?php

declare(strict_types=1);

namespace Flex\Notifications\Inbox\Contracts;

use Flex\Notifications\Inbox\Data\CancelResult;
use Flex\Notifications\Inbox\Data\InboxPage;
use Flex\Notifications\Inbox\Data\InboxQuery;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Flex\Notifications\Inbox\Data\NotificationInput;
use Flex\Notifications\Inbox\Data\NotificationRef;
use Flex\Notifications\Inbox\Data\UnreadCount;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface NotificationCenter
{
    public function notify(NotificationContext $context, NotificationInput $input): NotificationRef;

    public function cancel(NotificationContext $context, string $notificationId): CancelResult;

    public function markRead(NotificationContext $context, string $notificationId): void;

    public function inbox(NotificationContext $context, InboxQuery $query): InboxPage;

    public function unreadCount(NotificationContext $context): UnreadCount;
}
