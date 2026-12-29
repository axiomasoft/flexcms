<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use LogicException;
use Packman\Attributes\Internal;

/** Lock through core ports only; all Forum row writes remain in the owner Persist. */
#[Internal]
final readonly class LockPostAuthority implements Stage
{
    public function __construct(private ChannelAccess $channels, private MessageTransitions $messages, private MessageAccess $visibility) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof AcceptAnswerCommand && ! $command instanceof ResolveFlagCommand
            && ! $command instanceof HidePostCommand && ! $command instanceof RestorePostCommand
            && ! $command instanceof FlagPostCommand && ! $command instanceof CastVoteCommand) {
            throw new LogicException('Post authority requires a registered Forum command.');
        }

        if ($context->phase() === Phase::Lock) {
            $channel = $this->channels->lock($context, $command->channel->id);
            $context->put($channel);
            $id = match (true) {
                $command instanceof AcceptAnswerCommand => $command->messageId,
                $command instanceof ResolveFlagCommand => StoredValue::string($command->flag->getAttribute('message_id')),
                default => $command->message->id->value,
            };
            $context->put($this->messages->lock($context, $channel, MessageId::from($id)));

            return;
        }
        $action = match ($context->operation()) {
            ForumPlugin::ACCEPT_ANSWER => ForumAction::AcceptAnswer,
            ForumPlugin::CAST_VOTE => ChannelAction::InteractWithExtension,
            ForumPlugin::FLAG_POST => null,
            default => ChannelAction::DeleteAnyMessage,
        };
        $write = in_array($context->operation(), [ForumPlugin::ACCEPT_ANSWER, ForumPlugin::CAST_VOTE, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST], true);
        $authorized = $context->has(AuthorizedChannel::class) ? $context->get(AuthorizedChannel::class)
            : $this->channels->reauthorize($context, $context->get(LockedChannel::class), $action, $write ? ChannelAccessIntent::Write : ChannelAccessIntent::Read);
        $this->visibility->requireVisible($context, $authorized, $context->get(LockedMessage::class), in_array($context->operation(), [ForumPlugin::ACCEPT_ANSWER, ForumPlugin::CAST_VOTE], true) ? MessageVisibilityRequirement::Stream : MessageVisibilityRequirement::Viewer);

        if (! $context->has(AuthorizedChannel::class)) {
            $context->put($authorized);
        }
    }
}
