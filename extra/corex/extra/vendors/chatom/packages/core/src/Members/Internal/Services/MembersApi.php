<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\FindMember;
use Chatom\Members\Data\ListMembers;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Data\MuteMember;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Data\UnmuteMember;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Data\Page;
use Chatom\Support\Internal\Values;
use Chatom\Support\Internal\Views\PageMapper;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MembersApi implements Members
{
    public function __construct(
        private ChannelService $channels,
        private ActorDirectory $actors,
        private SpaceRegistry $spaces,
        private MemberViewMapper $views,
        private ChannelRepository $repository,
    ) {}

    public function add(AddMember $command): MemberView
    {
        return $this->views->map($this->channels->addMember(
            channel: $this->channel($command->channel->value, $command->space?->value),
            actor: $this->actors->resolve($command->member),
            role: $command->role,
            caller: $this->caller($command->actor),
        ));
    }

    public function remove(RemoveMember $command): void
    {
        $this->channels->removeMember(
            channel: $this->channel($command->channel->value, $command->space?->value),
            actor: $this->actors->resolve($command->member),
            caller: $this->caller($command->actor),
        );
    }

    public function changeRole(ChangeMemberRole $command): MemberView
    {
        return $this->views->map($this->channels->updateRole(
            channel: $this->channel($command->channel->value, $command->space?->value),
            actor: $this->actors->resolve($command->member),
            role: $command->role,
            expectedRevision: $command->expectedRevision,
            caller: $this->caller($command->actor),
        ));
    }

    public function mute(MuteMember $command): MemberView
    {
        return $this->views->map($this->channels->mute(
            channel: $this->channel($command->channel->value, $command->space?->value),
            actor: $this->actors->resolve($command->member),
            until: $command->until,
            caller: $this->caller($command->actor),
        ));
    }

    public function unmute(UnmuteMember $command): MemberView
    {
        return $this->views->map($this->channels->unmute(
            channel: $this->channel($command->channel->value, $command->space?->value),
            actor: $this->actors->resolve($command->member),
            caller: $this->caller($command->actor),
        ));
    }

    public function find(FindMember $query): ?MemberView
    {
        $space = $this->spaceId($query->space?->value);
        $channel = $this->channel($query->channel->value, $query->space?->value);
        $member = $this->repository->memberOf(Values::string($channel->getKey()), $query->member, $space);

        return $member instanceof ChannelMember ? $this->views->map($member) : null;
    }

    public function list(ListMembers $query): Page
    {
        $space = $this->spaceId($query->space?->value);
        $channel = $this->channel($query->channel->value, $query->space?->value);
        $page = $this->repository->paginateMembers(Values::string($channel->getKey()), $query->cursor, $query->limit, $space);

        return PageMapper::fromCursor($page, $this->views->map(...));
    }

    private function caller(?ActorRef $ref): ?Actor
    {
        return $ref instanceof ActorRef ? $this->actors->resolve($ref) : null;
    }

    private function spaceId(?string $space): string
    {
        return $this->spaces->get($space ?? 'default')->getId();
    }

    private function channel(string $id, ?string $space): Channel
    {
        return $this->channels->find($id, $this->spaceId($space))
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
    }
}
