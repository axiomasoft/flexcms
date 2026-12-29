<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Internal\Data\ReactionInput;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeReaction implements Stage
{
    public function __construct(private ChannelRepository $channels, private MessageRepository $messages, private SenderAuthorization $authorization) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ReactionInput);
        $locked = $context->has(LockedReaction::class) ? $context->get(LockedReaction::class)->context : null;
        $channel = $locked->channel ?? $this->channels->find(id: $input->channelId, space: $input->space)
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        $message = $locked === null ? $this->messages->findWithTrashed(id: $input->messageId, space: $input->space) : $locked->message;
        $member = $locked === null ? $this->authorization->memberOf(channelId: $input->channelId, userId: resolve(ActorDirectory::class)->refOf($input->actor), space: $input->space) : $locked->member;

        // A message the stream does not show (deleted, pending, hidden) takes no reaction, checked again under lock.
        if ($message instanceof Message && Values::string($message->getAttribute('channel_id')) === Values::string($channel->getKey())
            && MessageVisibility::stream()->shows($message)
            && $member instanceof ChannelMember && $member->left_at === null
            && $this->authorization->canReact(member: $member, channelType: Values::string($channel->getAttribute('type')))) {
            $this->authorization->assertNotArchived($channel);

            return;
        }

        if ($context->phase() === Phase::Authorize) {
            throw ReactionNotAllowedException::forMessage("Actor [{$input->actor->getChatomId()}] may not react on message [{$input->messageId}].");
        }
        $context->put(new TransitionOutcome(ReactionTransitionResult::rejected(ReactionTransitionCode::Unauthorized)));
    }
}
