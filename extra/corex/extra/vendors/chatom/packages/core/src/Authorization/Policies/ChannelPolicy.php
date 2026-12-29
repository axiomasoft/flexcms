<?php

declare(strict_types=1);

namespace Chatom\Authorization\Policies;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Channel-level authorization for the HTTP access layer. The decision reuses the
 * existing read-only evaluator (SenderAuthorization): membership comes from the
 * channel roster, and management actions (update/delete/addMember) consult the
 * ChannelTypeDefinition grant matrix — the rules are not re-implemented here.
 *
 * The acting subject is a Actor (chatom is headless), so the methods take the
 * actor explicitly rather than relying on an Authenticatable Gate user.
 *
 * Not final: a space may swap in its own policy via Space::policies(['channel' =>
 * CustomChannelPolicy::class]) and reuse the grant logic through parent::. The
 * subclass must itself be `readonly` (PHP only lets a readonly class be extended
 * by another readonly class).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
readonly class ChannelPolicy
{
    public function __construct(
        private Authorizer $authorization,
        private ActorDirectory $actors,
    ) {}

    /**
     * A member may view the channel.
     */
    public function view(Actor $actor, Channel $channel): bool
    {
        return $this->isMember($actor, $channel);
    }

    /**
     * Updating the channel requires the UpdateChannel grant for the actor's role.
     */
    public function update(Actor $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Deleting (and archiving) the channel requires the UpdateChannel grant: it is
     * a channel-management action reserved for privileged roles.
     */
    public function delete(Actor $actor, Channel $channel): bool
    {
        return $this->allows($actor, $channel, ChannelAction::UpdateChannel);
    }

    /**
     * Adding members requires the AddMembers grant; an actor may only seat itself when it already holds a seat.
     * The seat role follows the role order: anyone with the grant may seat a member or guest, a privileged caller
     * up to its own rank, an owner any role.
     */
    public function addMember(Actor $caller, Channel $channel, Actor $target, MemberRole $role = MemberRole::Member): bool
    {
        $callerRole = $this->roleOf($caller, $channel);

        if ($this->same($caller, $target)) {
            return $callerRole instanceof MemberRole && $this->rank($role) <= $this->rank($callerRole);
        }

        if (! $this->allows($caller, $channel, ChannelAction::AddMembers)) {
            return false;
        }

        return $this->rank($role) <= $this->rank(MemberRole::Member)
            || ($callerRole instanceof MemberRole && $callerRole->isPrivileged() && $this->rank($role) <= $this->rank($callerRole));
    }

    /**
     * Removing members requires the RemoveMembers grant, except a member may leave
     * their own seat. A non-owner removes only seats ranked below its own.
     */
    public function removeMember(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ($this->same($caller, $target)) {
            return true;
        }

        return $this->allows($caller, $channel, ChannelAction::RemoveMembers)
            && $this->mayActOnSeat($caller, $channel, $target);
    }

    /**
     * Role changes follow the role order owner > moderator > member > guest:
     * - a member may lower its own role, never raise it;
     * - changing another member needs the AddMembers grant and a privileged caller;
     * - an owner may change anyone; a moderator only members ranked below it, and to at most its own rank.
     */
    public function changeMemberRole(Actor $caller, Channel $channel, Actor $target, MemberRole $role): bool
    {
        $callerRole = $this->roleOf($caller, $channel);

        if (! $callerRole instanceof MemberRole) {
            return false;
        }

        if ($this->same($caller, $target)) {
            return $this->rank($role) <= $this->rank($callerRole);
        }

        if (! $callerRole->isPrivileged() || ! $this->allows($caller, $channel, ChannelAction::AddMembers)) {
            return false;
        }

        if ($callerRole === MemberRole::Owner) {
            return true;
        }

        $targetRole = $this->roleOf($target, $channel);

        return $targetRole instanceof MemberRole
            && $this->rank($targetRole) < $this->rank($callerRole)
            && $this->rank($role) <= $this->rank($callerRole);
    }

    /**
     * Muting requires the MuteMembers grant, except a member may mute themselves.
     * A non-owner mutes only seats ranked below its own.
     */
    public function muteMember(Actor $caller, Channel $channel, Actor $target): bool
    {
        if ($this->same($caller, $target)) {
            return $this->isMember($caller, $channel);
        }

        return $this->allows($caller, $channel, ChannelAction::MuteMembers)
            && $this->mayActOnSeat($caller, $channel, $target);
    }

    /**
     * Whether the actor's role is granted the action in the channel (membership +
     * grant + not-muted), via the shared evaluator.
     */
    private function allows(Actor $actor, Channel $channel, ChannelAction $action): bool
    {
        return $this->authorization->can(
            $this->actors->refOf($actor),
            $action,
            ChannelId::from(Values::string($channel->getKey())),
            $this->spaceId($channel),
        );
    }

    private function isMember(Actor $actor, Channel $channel): bool
    {
        return $this->roleOf($actor, $channel) instanceof MemberRole;
    }

    private function roleOf(Actor $actor, Channel $channel): ?MemberRole
    {
        $member = $this->authorization->memberOf(
            ChannelId::from(Values::string($channel->getKey())),
            $this->actors->refOf($actor),
            $this->spaceId($channel),
        );

        return $member instanceof MemberView ? $member->role : null;
    }

    /** The same actor means the same type and id: two actor types may share an id. */
    private function same(Actor $caller, Actor $target): bool
    {
        return $this->actors->refOf($caller)->equals($this->actors->refOf($target));
    }

    /**
     * The rank rule of role changes applies to removal and muting too: an owner acts on any seat, anyone else only on
     * seats ranked below its own, so a moderator cannot remove or mute a peer moderator and a custom grant of the action
     * to members never reaches moderators.
     */
    private function mayActOnSeat(Actor $caller, Channel $channel, Actor $target): bool
    {
        $callerRole = $this->roleOf($caller, $channel);

        if ($callerRole === MemberRole::Owner) {
            return true;
        }

        $targetRole = $this->roleOf($target, $channel);

        return ! $targetRole instanceof MemberRole
            || ($callerRole instanceof MemberRole && $this->rank($targetRole) < $this->rank($callerRole));
    }

    private function rank(MemberRole $role): int
    {
        return match ($role) {
            MemberRole::Owner => 3,
            MemberRole::Moderator => 2,
            MemberRole::Member => 1,
            MemberRole::Guest => 0,
        };
    }

    private function spaceId(Channel $channel): SpaceId
    {
        $space = $channel->chatomSpaceId();

        return SpaceId::from($space);
    }
}
