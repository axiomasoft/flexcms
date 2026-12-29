<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\DeleteMessageInput;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeMessageDelete implements Stage
{
    public function __construct(
        private MessageRepository $messages,
        private SpacePolicyResolver $policies,
        private Authorizer $authorizer,
    ) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof DeleteMessageInput);
        $locked = $context->has(LockedMessageMutation::class) ? $context->get(LockedMessageMutation::class)->context : null;
        $message = $locked instanceof MessageTransitionContext
            ? $locked->message
            : $this->messages->findWithTrashed(id: $input->messageId, space: $context->space()->value);

        if (! $message instanceof Message || ! $this->policies->forMessage($message)->delete($input->actor, $message)) {
            throw ActionNotAllowedException::forMessage("Actor may not delete message [{$input->messageId}].");
        }

        // A withheld message is not deletable by its author alone (DeleteOwnMessage); moderators with
        // DeleteAnyMessage retain visibility and may still delete withheld messages.
        if (! $message->trashed() && ! MessageVisibility::stream()->shows($message)
            && ! $this->authorizer->can($context->actor(), ChannelAction::DeleteAnyMessage, ChannelId::from($input->channelId), $context->space())) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$input->messageId}].");
        }

        // Reauthorize under the locked channel and seat rows so custom ChannelPolicy::view() and active membership
        // hold atomically while still permitting deletion on archived channels (ChannelAccessIntent::Read).
        if ($locked instanceof MessageTransitionContext) {
            $context->put(resolve(ChannelAccess::class)->reauthorize($context, $context->get(LockedChannel::class), null, ChannelAccessIntent::Read));
        }
    }
}
