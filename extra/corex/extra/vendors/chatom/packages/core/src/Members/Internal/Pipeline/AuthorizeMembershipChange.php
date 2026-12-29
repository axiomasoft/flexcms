<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeMembershipChange implements Stage
{
    public function __construct(private ChannelRepository $channels, private ChannelPolicies $policies) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MembershipInput);
        $locked = $context->has(LockedMembership::class);
        $channel = $locked ? $context->get(LockedMembership::class)->context->channel : $this->channels->find(id: $input->channelId, space: $input->space);

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        }
        $policy = $this->policies->forChannel($channel);
        $allowed = match ($context->operation()) {
            'member.add' => $policy->addMember(caller: $input->caller, channel: $channel, target: $input->member, role: $input->role ?? MemberRole::Member),
            'member.remove' => $policy->removeMember(caller: $input->caller, channel: $channel, target: $input->member),
            'member.change-role' => $input->role instanceof MemberRole
                && $policy->changeMemberRole(caller: $input->caller, channel: $channel, target: $input->member, role: $input->role),
            default => $policy->muteMember(caller: $input->caller, channel: $channel, target: $input->member),
        };

        if ($allowed) {
            return;
        }

        if ($locked) {
            $context->put(new TransitionOutcome(MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized)));

            return;
        }

        throw ActionNotAllowedException::forMessage("Actor may not change membership on channel [{$input->channelId}].");
    }
}
