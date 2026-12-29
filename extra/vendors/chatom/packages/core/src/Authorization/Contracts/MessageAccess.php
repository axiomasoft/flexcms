<?php

declare(strict_types=1);

namespace Chatom\Authorization\Contracts;

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageAccess
{
    public function requireVisible(OperationContext $context, AuthorizedChannel $channel, LockedMessage $message, MessageVisibilityRequirement $requirement): MessageSnapshot;
}
