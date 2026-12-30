<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Inbox\Exceptions;

use FlexCMS\Notifications\Errors\Enums\NotificationsErrorCode;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class NotificationOperationConflict extends CodedException
{
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(code: NotificationsErrorCode::NotificationOperationConflict, category: ErrorCategory::Conflict, retryable: false);
    }
}
