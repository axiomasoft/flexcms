<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Data\MessageId;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockMessageChannel implements Stage
{
    public function __construct(private NodeActions $nodes) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $channelHandle = resolve(ChannelAccess::class)->lock($context, ChannelId::from($input->channelId));
        $messageHandle = resolve(MessageTransitions::class)->lock($context, $channelHandle, MessageId::from($input->messageId));
        $context->put($channelHandle);
        $context->put($messageHandle);
        // The document, kind, version and child row must all come from the locked state,
        // before receipt intent is computed or a handler makes a transition.
        $node = $this->nodes->resolve(messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space, locked: true);
        $context->put(new LockedNodeAction($channelHandle, $messageHandle, $node));
    }
}
