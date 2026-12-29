<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockMessage implements Stage
{
    public function __construct(private MessageRepository $messages) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput || $input instanceof DeleteMessageInput);
        $lockedChannel = resolve(ChannelAccess::class)->lock($context, ChannelId::from($input->channelId));
        $context->put($lockedChannel);
        $locked = $this->messages->lockMessageTransition(
            channelId: $input->channelId,
            messageId: $input->messageId,
            space: $context->space()->value,
            lockedChannel: resolve(OperationHandles::class)->lockedChannelModel($context, $lockedChannel),
        );
        $context->put(new LockedMessageMutation($locked));
    }
}
