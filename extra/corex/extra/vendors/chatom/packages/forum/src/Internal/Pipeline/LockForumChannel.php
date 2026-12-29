<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockForumChannel implements Stage
{
    public function __construct(private ChannelAccess $channels) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        $id = match (true) {
            $command instanceof MarkTopicReadCommand => $command->channel->id,
            $command instanceof SetSubscriptionCommand && $command->targetType === ForumSubscriptionTarget::Topic => ChannelId::from($command->targetId),
            default => null,
        };

        if ($id instanceof ChannelId) {
            try {
                $context->put($this->channels->lock($context, $id));
            } catch (ChannelNotFoundException $error) {
                if ($command instanceof SetSubscriptionCommand) {
                    throw ValidationException::withMessages(['target_id' => ['The subscription target does not exist.']]);
                }

                throw $error;
            }
        }
    }
}
