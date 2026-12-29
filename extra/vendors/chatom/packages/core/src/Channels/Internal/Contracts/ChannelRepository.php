<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Data\MembershipTransitionContext;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Models\ChannelMember;
use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use stdClass;

/**
 * Read/store access to channels and the membership lookups the send pipeline
 * needs, resolved space-aware: models and physical tables come from the
 * space map. The optional $space argument selects the space; null resolves the
 * default space through the central SpaceRegistry.
 */
#[Internal]
interface ChannelRepository
{
    /**
     * Persist a new channel from already-validated attributes. Stays inside the
     * caller's transaction and dispatches no events.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, ?string $space = null): Channel;

    /**
     * Apply a partial update to a channel and return it refreshed. Stays inside
     * the caller's transaction and dispatches no events.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Channel $channel, array $attributes): Channel;

    /**
     * Soft-delete a channel: the default space's Channel model uses SoftDeletes,
     * so delete() stamps deleted_at and keeps the row recoverable (consistent with
     * messages). Stays inside the caller's transaction and dispatches no events.
     */
    public function delete(Channel $channel): void;

    /** Lock a channel, including a tombstone, for an intent-changing mutation. */
    public function lockChannelTransition(string $channelId, ?string $space = null): Channel;

    /**
     * Lock a channel (a tombstone too) shared, as the first lock of an operation that takes no channel row for update:
     * every operation meets the others at the channel row before it asks for a seat or a message, so none waits for
     * rows another holds in the opposite order. Null when the row is gone.
     */
    public function lockChannelShared(string $channelId, ?string $space = null): ?Channel;

    /**
     * Compare-and-swap mutable columns on an already locked channel.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult;

    /** Compare-and-swap a soft deletion on an already locked channel. */
    public function transitionChannelDelete(Channel $channel, int $expectedRevision): ChannelTransitionResult;

    /**
     * Look up a channel by its key within a space, or null when absent.
     */
    public function find(string $id, ?string $space = null): ?Channel;

    /**
     * Look up a channel including a soft-deleted tombstone. Authorization of a
     * repeated delete must still see the row the first delete already hid.
     */
    public function findIncludingTrashed(string $id, ?string $space = null): ?Channel;

    /**
     * Cursor-paginated active channels an actor belongs to, newest-activity
     * first. Archived channels are excluded unless $includeArchived is set;
     * $channelIds narrows the page to the channels the reader may view.
     *
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds
     * @return CursorPaginator<int, Channel>
     */
    public function paginateForUser(
        ActorRef $userId,
        ?string $type = null,
        bool $includeArchived = false,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator;

    /**
     * Cursor-paginated active roster of a channel. Never materialises
     * the full membership set; the page bound is the pagination limit.
     *
     * @return CursorPaginator<int, ChannelMember>
     */
    public function paginateMembers(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator;

    /**
     * Cursor-paginated active members restricted to a closed set of actor types (e.g. registered agents).
     *
     * @param  list<string>  $actorTypes
     * @return CursorPaginator<int, ChannelMember>
     */
    public function paginateMembersByActorTypes(
        string $channelId,
        array $actorTypes,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator;

    /**
     * Unread messages across every active membership of an actor, as one
     * statement. Does not pluck memberships then count
     * per channel.
     */
    public function totalUnreadForUser(ActorRef $userId, ?string $space = null): int;

    /**
     * Seat the initial roster of a channel created by the caller's transaction: the owner first, then each member.
     * Nobody else can see the channel yet, so no row is locked or looked up: one INSERT per seat and one member_count
     * write for the batch. $members are distinct and exclude the owner.
     *
     * @param  list<ActorRef>  $members
     * @return list<ChannelMember> owner first
     */
    public function seatNewRoster(Channel $channel, ActorRef $owner, array $members, ?string $space = null): array;

    /**
     * Lock the channel row and the target membership row (when present) for update.
     * Must run inside the caller's space transaction.
     */
    public function lockMembershipTransition(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): MembershipTransitionContext;

    /**
     * Lock the channel row for a send or message mutation. Must run inside the
     * caller's space transaction before the receipt savepoint work.
     */
    public function lockChannelForSend(string $channelId, ?string $space = null): Channel;

    /**
     * Add or rejoin a seat at the named role under an already-locked context.
     */
    public function transitionMembershipAdd(
        MembershipTransitionContext $context,
        MemberRole $role,
        bool $bootstrap = false,
    ): MembershipTransitionResult;

    /**
     * Soft-remove an active seat under an already-locked context.
     */
    public function transitionMembershipRemove(
        MembershipTransitionContext $context,
    ): MembershipTransitionResult;

    /**
     * Change role when the expected membership revision matches.
     */
    public function transitionMembershipRole(
        MembershipTransitionContext $context,
        MemberRole $role,
        int $expectedRevision,
    ): MembershipTransitionResult;

    /**
     * Set or clear mute under an already-locked context.
     */
    public function transitionMembershipMute(
        MembershipTransitionContext $context,
        ?DateTimeInterface $until,
    ): MembershipTransitionResult;

    /**
     * Soft-remove an actor's active membership (sets left_at). Idempotent: a
     * non-member is a no-op.
     */
    public function removeMember(string $channelId, ActorRef $userId, ?string $space = null): void;

    /**
     * The canonical direct (1:1) channel for an ordered member pair, or
     * null (a deterministic id keeps one channel per pair).
     */
    public function findDirectChannel(string $channelId, ?string $space = null): ?Channel;

    /**
     * Active channels an actor belongs to, newest-activity first.
     *
     * @return Collection<int, Channel>
     */
    public function getForUser(ActorRef $userId, ?string $space = null): Collection;

    /**
     * Mark a channel archived (soft archive via archived_at).
     */
    public function archive(Channel $channel): void;

    /**
     * The active membership of an actor in a channel, or null when they are not
     * a current member (left_at is null = active).
     */
    public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember;

    /**
     * Every active membership of a channel (left_at is null). Used by presence
     * and readBy. Roster pages must use paginateMembers.
     *
     * @return Collection<int, ChannelMember>
     */
    public function activeMembers(string $channelId, ?string $space = null): Collection;

    /**
     * Active seats whose watermark is at or past $position, excluding one actor.
     * A null watermark is not a read. The sender of the message is the excluded actor.
     *
     * @return Collection<int, ChannelMember>
     */
    public function membersReadThrough(string $channelId, int $position, ActorRef $except, ?string $space = null): Collection;

    /**
     * Every active membership held by an actor across channels (left_at is null).
     * Total-unread uses totalUnreadForUser; this remains a bounded lookup for
     * callers that already have a small actor roster.
     *
     * @return Collection<int, ChannelMember>
     */
    public function membershipsOf(ActorRef $userId, ?string $space = null): Collection;

    /**
     * Advance a member's watermark to a message and reset their unread counter.
     * Stamps last_read_at; stays inside the caller's transaction.
     */
    public function markMemberRead(
        ChannelMember $member,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
    ): ChannelMember;

    /**
     * Lock an actor's active membership row and read it as committed now, after the operation's channel lock (channel,
     * target rows, then seats): read.mark and the seats SenderAuthorization holds while an operation decides.
     */
    public function lockActiveMember(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): ?ChannelMember;

    /**
     * Atomically advance last_read_position only when the candidate is greater.
     */
    public function advanceReadWatermark(
        ChannelMember $member,
        int $targetPosition,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
        ?string $space = null,
    ): ReadWatermarkAdvanceResult;

    /**
     * Whether an actor is an active member of a channel.
     */
    public function isMember(string $channelId, ActorRef $userId, ?string $space = null): bool;

    /**
     * The role an actor holds in a channel, or null when they are not a member.
     */
    public function roleOf(string $channelId, ActorRef $userId, ?string $space = null): ?MemberRole;

    /**
     * Active members of a channel who have notifications enabled, excluding the
     * given actor. Drives offline push fan-out.
     *
     * @return Collection<int, ActorRef>
     */
    public function notifiableMembers(string $channelId, ActorRef $except, ?string $space = null): Collection;

    /**
     * Raw event-cutoff cohort in native key order, including ineligible seats.
     *
     * @return Collection<int, stdClass>
     */
    public function notificationPage(string $channelId, int $messagePosition, string|int|null $cursor, ?string $space = null): Collection;

    /** Current exact seat identity; no model hydration. */
    public function notificationSeat(string $memberId, string $channelId, ActorRef $actor, ?string $space = null): ?stdClass;
}
