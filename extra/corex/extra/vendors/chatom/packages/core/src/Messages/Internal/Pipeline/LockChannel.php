<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockChannel implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $handle = resolve(ChannelAccess::class)->lock($context, ChannelId::from($data->channelId));
        $context->put($handle);
        $context->put(new LockedSendChannel(resolve(OperationHandles::class)->channel($context, $handle)['row']));
    }
}
