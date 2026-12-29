<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeChannelMutation implements Stage
{
    public function __construct(
        private ChannelRepository $channels,
        private SpacePolicyResolver $policies,
        private SenderAuthorization $authorization,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ChannelTransitionInput);
        $channel = $context->has(LockedChannelTransition::class) ? $context->get(LockedChannelTransition::class)->channel : $this->channels->findIncludingTrashed(id: $input->channelId, space: $input->space);

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        }
        $verb = substr($context->operation(), strlen('channel.'));
        $policy = $this->policies->forChannel($channel);
        $allowed = $verb === 'update' ? $policy->update($input->actor, $channel) : $policy->delete($input->actor, $channel);

        if (! $allowed && $verb === 'delete' && $channel->trashed() && $policy::class === ChannelPolicy::class) {
            $member = $this->authorization->memberOf(channelId: $input->channelId, userId: $this->actors->refOf($input->actor), space: $input->space);
            $allowed = $member instanceof ChannelMember && $this->authorization->allows(
                member: $member,
                action: ChannelAction::UpdateChannel,
                channelType: Values::string($channel->getAttribute('type')),
            );
        }

        if (! $allowed) {
            throw ActionNotAllowedException::forMessage("Actor may not {$verb} channel [{$input->channelId}].");
        }
    }
}
