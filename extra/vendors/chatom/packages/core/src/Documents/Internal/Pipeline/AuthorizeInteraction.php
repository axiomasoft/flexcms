<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Enums\MessageVisibilityRequirement;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeInteraction implements Stage
{
    public function __construct(private ChannelRepository $channels, private SenderAuthorization $authorization) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        if ($context->phase() === Phase::Reauthorize && $context->has(LockedChannel::class)) {
            $authorized = resolve(ChannelAccess::class)->reauthorize($context, $context->get(LockedChannel::class), ChannelAction::InteractWithExtension, ChannelAccessIntent::Write);
            resolve(MessageAccess::class)->requireVisible($context, $authorized, $context->get(LockedMessage::class), MessageVisibilityRequirement::Stream);
            $context->put($authorized);

            return;
        }
        $channel = $this->channels->find(id: $input->channelId, space: $input->space);

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        }
        $member = $this->authorization->memberOf(channelId: $input->channelId, userId: resolve(ActorDirectory::class)->refOf($input->actor), space: $input->space);

        if (! $member instanceof ChannelMember || ! $this->authorization->canInteract(member: $member, channelType: Values::string($channel->getAttribute('type')))) {
            throw ActionNotAllowedException::forMessage("Actor [{$input->actor->getChatomId()}] may not interact with nodes in channel [{$input->channelId}].");
        }
    }
}
