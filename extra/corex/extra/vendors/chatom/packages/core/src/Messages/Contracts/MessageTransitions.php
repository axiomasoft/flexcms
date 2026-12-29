<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageTransitionResult;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageTransitions
{
    public function lock(OperationContext $context, LockedChannel $channel, MessageId $message): LockedMessage;

    public function transition(OperationContext $context, AuthorizedChannel $channel, LockedMessage $locked, TransitionMessageStatus $command): MessageTransitionResult;
}
