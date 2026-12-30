<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Inbox\Contracts;

use FlexCMS\Notifications\Inbox\Data\CancelResult;
use FlexCMS\Notifications\Inbox\Data\InboxPage;
use FlexCMS\Notifications\Inbox\Data\InboxQuery;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use FlexCMS\Notifications\Inbox\Data\NotificationInput;
use FlexCMS\Notifications\Inbox\Data\NotificationRef;
use FlexCMS\Notifications\Inbox\Data\UnreadCount;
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
