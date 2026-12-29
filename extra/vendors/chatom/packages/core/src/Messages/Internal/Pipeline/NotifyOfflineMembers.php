<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Notifications\Internal\PushDispatchPolicy;
use Chatom\Notifications\Internal\WakePushRelay;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NotifyOfflineMembers implements Stage
{
    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        // A silent message and one the stream withholds (pending) notify nobody.
        if ($data->silent || $context->get(CompletedMessage::class)->message->status->isHiddenFromStream()) {
            return;
        }

        $policy = $context->get(PushDispatchPolicy::class);

        if (! $policy->enabled) {
            return;
        }

        dispatch(new WakePushRelay($context->space()->value));
    }
}
