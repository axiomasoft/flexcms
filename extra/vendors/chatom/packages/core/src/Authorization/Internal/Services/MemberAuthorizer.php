<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MemberAuthorizer implements Authorizer
{
    public function __construct(
        private SenderAuthorization $authorization,
        private MemberViewMapper $members,
    ) {}

    public function memberOf(ChannelId $channel, ActorRef $actor, ?SpaceId $space = null): ?MemberView
    {
        $member = $this->authorization->memberOf(
            channelId: $channel->value,
            userId: $actor,
            space: $space?->value,
        );

        return $member instanceof ChannelMember ? $this->members->map($member) : null;
    }

    public function can(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): bool
    {
        $member = $this->authorization->memberOf(
            channelId: $channel->value,
            userId: $actor,
            space: $space?->value,
        );

        if (! $member instanceof ChannelMember) {
            return false;
        }

        $model = $this->authorization->channelOf($channel->value, $space?->value);

        if (! $model instanceof Channel || $model->trashed()) {
            return false;
        }

        return $this->authorization->allows(
            member: $member,
            action: $action,
            channelType: Values::string($model->getAttribute('type')),
        );
    }

    public function authorize(ActorRef $actor, GrantableAction $action, ChannelId $channel, ?SpaceId $space = null): void
    {
        if (! $this->can($actor, $action, $channel, $space)) {
            throw ActionNotAllowedException::forMessage('This action is unauthorized.');
        }
    }
}
