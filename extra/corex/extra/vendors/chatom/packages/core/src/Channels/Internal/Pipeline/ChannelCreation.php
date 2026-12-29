<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Events\MemberAdded;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Members\Pipeline\BootstrappedMembers;
use Chatom\Members\Pipeline\MembershipMutation;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingEvents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;
use RuntimeException;

/** Shared bootstrap of a channel roster and its creation facts. */
#[Internal]
final readonly class ChannelCreation
{
    public function __construct(private ChannelRepository $channels, private ChannelViewMapper $channelViews, private MemberViewMapper $memberViews, private SpaceRegistry $spaces) {}

    public function seat(Channel $channel, ActorRef $userId, MemberRole $role, string $space): ChannelMember
    {
        $channelId = Values::string($channel->getKey());
        $locked = $this->channels->lockMembershipTransition(channelId: $channelId, userId: $userId, space: $space);
        $result = $this->channels->transitionMembershipAdd(context: $locked, role: $role, bootstrap: true);
        // The transition projects member_count onto the locked row; keep the caller's
        // instance in step so the create response and ChannelCreated carry the roster size.
        $channel->setRawAttributes($locked->channel->getAttributes(), sync: true);

        return $result->member ?? throw new RuntimeException("Unable to seat [{$userId}] on channel [{$channelId}]: {$result->code->value}.");
    }

    /** @param list<ChannelMember> $seated */
    public function record(OperationContext $context, Channel $channel, array $seated, bool $outbox): void
    {
        $channelId = Values::string($channel->getKey());
        PendingProjections::of($context)->add(fn (): BootstrappedMembers => new BootstrappedMembers(array_map(
            static fn (ChannelMember $member): MembershipMutation => new MembershipMutation($channelId, Values::string($member->actor_id), $member->channel_role, $member->actor_type, 'member.added:'.Values::string($member->getKey())),
            $seated,
        )));

        if ($outbox) {
            OutboxIntents::of($context)->add(event: OutboxEvent::ChannelCreated, eventId: 'channel.created:'.$channelId, payload: ['channel_id' => $channelId, 'type' => $channel->type, 'created_by' => get_object_vars($context->actor())], topic: $channelId, resourceRevision: $channel->revision);
            foreach ($seated as $member) {
                OutboxIntents::of($context)->add(event: OutboxEvent::MemberAdded, eventId: 'member.added:'.Values::string($member->getKey()), payload: ['channel_id' => $channelId, 'member' => get_object_vars(ActorRef::of($member->actor_type, $member->actor_id)), 'role' => $member->channel_role->value], topic: $channelId, resourceRevision: $member->revision);
            }
        }
        PendingEvents::of($context)->add(fn (): ChannelCreated => new ChannelCreated(space: $context->space(), channel: $this->channelViews->map($channel, $this->spaces->get($context->space()->value))));
        foreach ($seated as $member) {
            PendingEvents::of($context)->add(fn (): MemberAdded => new MemberAdded(space: $context->space(), channel: ChannelId::from($channelId), member: $this->memberViews->map($member)));
        }
    }
}
