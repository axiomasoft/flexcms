<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Internal\Reads\SqlChannelListing;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Data\MembershipTransitionContext;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Internal\Data\ReadWatermarkAdvanceResult;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\Persistence\SpaceKeyBinder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator as ConcreteCursorPaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use stdClass;

/**
 * Eloquent-backed channel store/read plus the membership lookups the send
 * pipeline relies on (AuthorizeSender). Resolved space-aware: channel
 * and member model classes come from the space's model map. Opens no
 * transactions and dispatches no events.
 */
#[Internal]
final readonly class EloquentChannelRepository implements ChannelRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
        private SpaceKeyBinder $keys,
        private SqlChannelListing $listing,
    ) {}

    public function create(array $attributes, ?string $space = null): Channel
    {
        $channel = $this->channel(space: $space);
        $channel->fill(array_replace($attributes, ['revision' => 1]));

        // The list orders by (last_message_at desc, id desc) — both must be
        // non-null for cursor pagination to be stable on SQLite and PG. A fresh
        // channel has no messages yet, so seed last_message_at from the creation
        // time; the first message advances it. This keeps message-less channels
        // (e.g. direct rooms) addressable by the cursor.
        if ($channel->getAttribute('last_message_at') === null) {
            $channel->setAttribute('last_message_at', $channel->freshTimestamp());
        }

        $channel->save();

        return $channel;
    }

    public function update(Channel $channel, array $attributes): Channel
    {
        $channel->fill($attributes);
        $channel->save();

        return $channel;
    }

    public function delete(Channel $channel): void
    {
        $channel->delete();
    }

    public function lockChannelShared(string $channelId, ?string $space = null): ?Channel
    {
        $channel = $this->channel(space: $space);

        return $channel->newQuery()
            ->withTrashed()
            ->where($channel->getKeyName(), $this->keys->bind($space, $channelId))
            ->sharedLock()
            ->first();
    }

    public function lockChannelTransition(string $channelId, ?string $space = null): Channel
    {
        $channel = $this->channel(space: $space);

        return $channel->newQuery()
            ->withTrashed()
            ->where($channel->getKeyName(), $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first()
            ?? throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
    }

    /** @param array<string, mixed> $attributes */
    public function transitionChannelUpdate(Channel $channel, array $attributes, int $expectedRevision): ChannelTransitionResult
    {
        if ($channel->trashed()) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::InvalidIntent);
        }

        if ($channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $channel->fill($attributes);

        if (! $channel->isDirty()) {
            return ChannelTransitionResult::unchanged($channel);
        }

        $updated = $channel->newQuery()
            ->where($channel->getKeyName(), $this->keys->bind($channel->chatomSpaceId(), Values::string($channel->getKey())))
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->toBase()->update([
                ...$channel->getDirty(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        return ChannelTransitionResult::created($channel->fresh() ?? $channel);
    }

    public function transitionChannelDelete(Channel $channel, int $expectedRevision): ChannelTransitionResult
    {
        if ($channel->trashed()) {
            return ChannelTransitionResult::unchanged($channel);
        }

        if ($channel->revision !== $expectedRevision) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        $updated = $channel->newQuery()
            ->where($channel->getKeyName(), $this->keys->bind($channel->chatomSpaceId(), Values::string($channel->getKey())))
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->update([
                'deleted_at' => now(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return ChannelTransitionResult::rejected(ChannelTransitionCode::StaleRevision);
        }

        return ChannelTransitionResult::created($channel->newQuery()->withTrashed()->where(
            $channel->getKeyName(),
            $this->keys->bind($channel->chatomSpaceId(), Values::string($channel->getKey())),
        )->first() ?? $channel);
    }

    public function find(string $id, ?string $space = null): ?Channel
    {
        if (! $this->keys->wellFormed(id: $id, space: $space)) {
            return null;
        }

        $model = $this->channel(space: $space);

        return $model->newQuery()->where($model->getKeyName(), $this->keys->bind($space, $id))->first();
    }

    public function findIncludingTrashed(string $id, ?string $space = null): ?Channel
    {
        if (! $this->keys->wellFormed(id: $id, space: $space)) {
            return null;
        }

        $model = $this->channel(space: $space);

        return $model->newQuery()->withTrashed()->where($model->getKeyName(), $this->keys->bind($space, $id))->first();
    }

    public function paginateForUser(
        ActorRef $userId,
        ?string $type = null,
        bool $includeArchived = false,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator {
        $limit = PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->clamp($limit);

        $channel = $this->channel(space: $space);

        $query = $channel->newQuery();
        $this->listing->constrainChannels(
            $query->getQuery(), SpaceId::from($space ?? 'default'), $userId, $channel->getTable(),
        );
        $query
            ->when($channelIds !== null, fn (Builder $q) => $q->whereIn($channel->getQualifiedKeyName(), $channelIds))
            ->when($type !== null, fn (Builder $q) => $q->where('type', $type))
            ->unless($includeArchived, fn (Builder $q) => $q->whereNull('archived_at'))
            ->latest('last_message_at')
            ->orderByDesc($channel->getKeyName());

        return $query->cursorPaginate(
            perPage: $limit,
            cursor: $cursor ?? '',
        );
    }

    public function paginateMembers(
        string $channelId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->clamp($limit);
        $model = $this->member(space: $space);

        return $model->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->whereNull('left_at')
            ->orderBy($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor ?? '',
            );
    }

    public function paginateMembersByActorTypes(
        string $channelId,
        array $actorTypes,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
    ): CursorPaginator {
        $limit = PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->clamp($limit);
        $types = array_values(array_unique(array_filter($actorTypes, static fn (string $type): bool => $type !== '')));

        if ($types === []) {
            return new ConcreteCursorPaginator([], $limit);
        }

        $model = $this->member(space: $space);

        return $model->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->whereIn('actor_type', $types)
            ->whereNull('left_at')
            ->orderBy($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor ?? '',
            );
    }

    public function totalUnreadForUser(ActorRef $userId, ?string $space = null): int
    {
        $member = $this->member(space: $space);
        $message = $this->message(space: $space);
        $membersTable = $member->getTable();
        $messagesTable = $message->getTable();
        $channelsTable = $this->channel(space: $space)->getTable();

        $connection = $message->getConnection();
        // A correlated range count seeks from each membership's watermark. A join with an OR-null
        // predicate can scan the complete channel history before applying that watermark.
        $unread = $connection->table($messagesTable)
            ->whereColumn("{$messagesTable}.channel_id", "{$membersTable}.channel_id")
            ->where(fn (\Illuminate\Database\Query\Builder $query) => $query->where("{$messagesTable}.sender_type", '!=', $userId->type)->orWhere("{$messagesTable}.sender_id", '!=', $userId->id))
            ->where("{$messagesTable}.silent", false)
            ->where("{$messagesTable}.position_source", PositionSource::Commit->value);
        MessageVisibility::forActor($userId, SpaceId::from($space ?? 'default'))->constrain($unread, $messagesTable);
        $unread->whereRaw(new UnreadRangeExpression($messagesTable, $membersTable))
            ->selectRaw('count(*)');
        $counts = $member->newQuery()
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereNull('left_at')
            ->whereExists(fn (\Illuminate\Database\Query\Builder $query) => $query->selectRaw('1')
                ->from($channelsTable)->whereColumn("{$channelsTable}.id", "{$membersTable}.channel_id")
                ->whereNull("{$channelsTable}.deleted_at"))
            ->selectSub($unread, 'unread');

        return (int) $connection->query()->fromSub($counts, 'member_unread')->sum('unread');
    }

    public function findDirectChannel(string $channelId, ?string $space = null): ?Channel
    {
        $channel = $this->channel(space: $space);

        return $channel->newQuery()
            ->where($channel->getKeyName(), $this->keys->bind($space, $channelId))
            ->where('type', 'direct')
            ->first();
    }

    public function getForUser(ActorRef $userId, ?string $space = null): Collection
    {
        $channel = $this->channel(space: $space);
        $query = $channel->newQuery();
        $this->restrictToMemberChannels(query: $query, userId: $userId, space: $space);

        return $query
            ->latest('last_message_at')
            ->get();
    }

    public function archive(Channel $channel): void
    {
        $channel->forceFill(['archived_at' => now()])->save();
    }

    public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
    {
        if (! $this->keys->wellFormed(id: $channelId, space: $space)) {
            return null;
        }

        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereNull('left_at')
            ->first();
    }

    public function activeMembers(string $channelId, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->whereNull('left_at')
            ->get();
    }

    public function membersReadThrough(string $channelId, int $position, ActorRef $except, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->whereNull('left_at')
            ->whereNotNull('last_read_position')
            ->where('last_read_position', '>=', $position)
            ->where(fn (Builder $query) => $query->where('actor_type', '!=', $except->type)->orWhere('actor_id', '!=', $except->id))
            ->get();
    }

    public function membershipsOf(ActorRef $userId, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereNull('left_at')
            ->get();
    }

    public function markMemberRead(
        ChannelMember $member,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
    ): ChannelMember {
        $member->forceFill([
            'last_read_message_id' => $lastReadMessageId,
            'last_read_at' => $readAt,
        ])->save();

        return $member;
    }

    public function lockActiveMember(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): ?ChannelMember {
        if (! $this->keys->wellFormed(id: $channelId, space: $space)) {
            return null;
        }

        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->first();
    }

    public function advanceReadWatermark(
        ChannelMember $member,
        int $targetPosition,
        string $lastReadMessageId,
        DateTimeInterface $readAt,
        ?string $space = null,
    ): ReadWatermarkAdvanceResult {
        $stored = $member->last_read_position;
        $storedPosition = $stored === null ? null : Values::integer($stored);

        if ($storedPosition !== null && $targetPosition <= $storedPosition) {
            return ReadWatermarkAdvanceResult::unchanged($member);
        }

        $updated = $this->member(space: $space)->newQuery()
            ->where($member->getKeyName(), $this->keys->bind($space, Values::string($member->getKey())))
            ->whereNull('left_at')
            ->where(function ($query) use ($targetPosition): void {
                $query->whereNull('last_read_position')
                    ->orWhere('last_read_position', '<', $targetPosition);
            })
            ->update([
                'last_read_position' => $targetPosition,
                'last_read_message_id' => $lastReadMessageId,
                'last_read_at' => $readAt,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            $member->refresh();

            return ReadWatermarkAdvanceResult::unchanged($member);
        }

        $member->refresh();

        return ReadWatermarkAdvanceResult::created($member, $lastReadMessageId);
    }

    public function lockMembershipTransition(
        string $channelId,
        ActorRef $userId,
        ?string $space = null,
    ): MembershipTransitionContext {
        $model = $this->channel(space: $space);
        $channel = $model->newQuery()
            ->where($model->getKeyName(), $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->lockForUpdate()
            ->first();

        return new MembershipTransitionContext(
            channel: $channel,
            userId: $userId,
            member: $member,
            space: $space,
        );
    }

    public function lockChannelForSend(string $channelId, ?string $space = null): Channel
    {
        $model = $this->channel(space: $space);
        $channel = $model->newQuery()
            ->where($model->getKeyName(), $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first();

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        return $channel;
    }

    public function seatNewRoster(Channel $channel, ActorRef $owner, array $members, ?string $space = null): array
    {
        $resolvedSpace = $this->spaces->get($space ?? 'default');
        $strategy = IdStrategy::from($resolvedSpace->idStrategyKey());
        $model = $this->member(space: $space);

        if ($strategy === IdStrategy::Bigint && $members === []) {
            $seated = [$this->seat(channel: $channel, userId: $owner, role: MemberRole::Owner, space: $space)];
            $channel->forceFill(['member_count' => 1])->save();

            return $seated;
        }

        $now = $model->fromDateTime($model->freshTimestamp());
        $channelId = $channel->getKey();
        $joinPosition = Values::integer($channel->getAttribute('next_message_position') ?? 0);

        $entries = [[$owner, MemberRole::Owner]];
        foreach ($members as $member) {
            $entries[] = [$member, MemberRole::Member];
        }

        $rows = [];
        foreach ($entries as [$actor, $role]) {
            $row = [
                'channel_id' => $channelId,
                'actor_type' => $actor->type,
                'actor_id' => $actor->id,
                'channel_role' => $role->value,
                'revision' => 1,
                'joined_at' => $now,
                'left_at' => null,
                'muted_until' => null,
                'last_read_message_id' => null,
                'last_read_at' => null,
                'last_read_position' => null,
                'notifications' => true,
                'notification_join_position' => $joinPosition,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($strategy === IdStrategy::Uuid7) {
                $row = ['id' => (string) Str::uuid7(), ...$row];
            } elseif ($strategy === IdStrategy::Ulid) {
                $row = ['id' => (string) Str::ulid(), ...$row];
            }

            $rows[] = $row;
        }

        $connection = $this->transactions->connection($resolvedSpace->spaceId());
        $table = $model->getTable();

        foreach (array_chunk($rows, 500) as $chunk) {
            $connection->table($table)->insert($chunk);
        }

        if ($strategy === IdStrategy::Bigint) {
            /** @var list<ChannelMember> $seated */
            $seated = $model->newQuery()
                ->where('channel_id', $channelId)
                ->orderBy($model->getKeyName())
                ->get()
                ->all();
        } else {
            $connectionName = $model->getConnectionName();
            $seated = [];
            foreach ($rows as $row) {
                $seated[] = $model->newFromBuilder($row, $connectionName);
            }
        }

        // The channel had no seats before this batch, so the active count is the batch size.
        $channel->forceFill(['member_count' => count($seated)])->save();

        return $seated;
    }

    public function transitionMembershipAdd(
        MembershipTransitionContext $context,
        MemberRole $role,
        bool $bootstrap = false,
    ): MembershipTransitionResult {
        if (! $bootstrap && (bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember) {
            $member = $this->seat(channel: $context->channel, userId: $context->userId, role: $role, space: $context->space);
            $this->shiftMemberCount(context: $context, delta: 1);

            return MembershipTransitionResult::created($member);
        }

        if ($member->left_at === null) {
            if ($member->channel_role === $role) {
                return MembershipTransitionResult::unchanged($member);
            }

            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $member->forceFill([
            'channel_role' => $role,
            'left_at' => null,
            'joined_at' => now(),
            'revision' => $member->revision + 1,
            'notification_join_position' => Values::integer($context->channel->getAttribute('next_message_position')),
        ])->save();
        $this->shiftMemberCount(context: $context, delta: 1);

        return MembershipTransitionResult::created($member);
    }

    public function transitionMembershipRemove(
        MembershipTransitionContext $context,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::unchanged($member);
        }

        if ($member->channel_role === MemberRole::Owner && $this->activeOwnerCount(context: $context) <= 1) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $member->forceFill(['left_at' => now(), 'revision' => $member->revision + 1])->save();
        $this->shiftMemberCount(context: $context, delta: -1);

        return MembershipTransitionResult::created($member);
    }

    public function transitionMembershipRole(
        MembershipTransitionContext $context,
        MemberRole $role,
        int $expectedRevision,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        if ($member->revision !== $expectedRevision) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::StaleRevision);
        }

        if ($member->channel_role === $role) {
            return MembershipTransitionResult::unchanged($member);
        }

        if ($member->channel_role === MemberRole::Owner
            && $role !== MemberRole::Owner
            && $this->activeOwnerCount(context: $context) <= 1) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $previous = $member->channel_role;
        $member->forceFill([
            'channel_role' => $role,
            'revision' => $expectedRevision + 1,
        ])->save();

        return MembershipTransitionResult::created(member: $member, previousRole: $previous);
    }

    public function transitionMembershipMute(
        MembershipTransitionContext $context,
        ?DateTimeInterface $until,
    ): MembershipTransitionResult {
        if ((bool) $context->channel->getAttribute('frozen')) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Frozen);
        }

        $member = $context->member;

        if (! $member instanceof ChannelMember || $member->left_at !== null) {
            return MembershipTransitionResult::rejected(MembershipTransitionCode::InvalidIntent);
        }

        $normalized = $until instanceof DateTimeInterface ? Date::instance($until) : null;

        if ($member->muted_until === null ? ! $normalized instanceof Carbon : ($normalized instanceof Carbon && $member->muted_until->equalTo($normalized))) {
            return MembershipTransitionResult::unchanged($member);
        }

        $member->forceFill(['muted_until' => $normalized])->save();

        return MembershipTransitionResult::created($member);
    }

    public function removeMember(string $channelId, ActorRef $userId, ?string $space = null): void
    {
        $context = $this->lockMembershipTransition(
            channelId: $channelId,
            userId: $userId,
            space: $space,
        );
        $this->transitionMembershipRemove(context: $context);
    }

    /** Insert a fresh active seat. */
    private function seat(Channel $channel, ActorRef $userId, MemberRole $role, ?string $space): ChannelMember
    {
        return $this->member(space: $space)->newQuery()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => $userId->type, 'actor_id' => $userId->id,
            'channel_role' => $role,
            'revision' => 1,
            'joined_at' => now(),
            'notifications' => true,
            'notification_join_position' => Values::integer($channel->getAttribute('next_message_position') ?? 0),
        ]);
    }

    /**
     * Move channels.member_count by one seat. The channel row is locked by lockMembershipTransition() for the whole
     * transition, so the loaded count is current and the delta exact; recounting the active roster instead cost an
     * O(roster) scan while holding that lock. Drift from writes outside the repository is chatom:doctor's finding and
     * MemberCountRebuilder's repair, never silently re-derived here.
     */
    private function shiftMemberCount(MembershipTransitionContext $context, int $delta): void
    {
        $count = Values::integer($context->channel->getAttribute('member_count')) + $delta;
        $context->channel->forceFill(['member_count' => max(0, $count)])->save();
    }

    private function activeOwnerCount(MembershipTransitionContext $context): int
    {
        $model = $this->member(space: $context->space);

        return count($model->newQuery()
            ->where('channel_id', $this->keys->bind($context->space, Values::string($context->channel->getKey())))
            ->whereNull('left_at')
            ->where('channel_role', MemberRole::Owner)
            ->toBase()
            ->limit(2)
            ->get([$model->getKeyName()])
            ->all());
    }

    public function isMember(string $channelId, ActorRef $userId, ?string $space = null): bool
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, space: $space) instanceof ChannelMember;
    }

    public function roleOf(string $channelId, ActorRef $userId, ?string $space = null): ?MemberRole
    {
        return $this->memberOf(channelId: $channelId, userId: $userId, space: $space)?->channel_role;
    }

    public function notifiableMembers(string $channelId, ActorRef $except, ?string $space = null): Collection
    {
        return $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->whereNull('left_at')
            ->where('notifications', true)
            ->where(fn (Builder $query) => $query->where('actor_type', '!=', $except->type)->orWhere('actor_id', '!=', $except->id))
            // Two columns, no models: a roster of thousands must not hydrate an Eloquent model per member on every send.
            ->toBase()
            ->get(['actor_type', 'actor_id'])
            ->map(static fn (object $row): ActorRef => ActorRef::of(Values::string($row->actor_type), Values::string($row->actor_id)))
            ->values();
    }

    public function notificationPage(string $channelId, int $messagePosition, string|int|null $cursor, ?string $space = null): Collection
    {
        $resolved = $this->spaces->get($space ?? 'default');
        $query = $this->transactions->connection($resolved->spaceId())->table($resolved->table('members'))
            ->where('channel_id', $this->keys->bind($space, $channelId))->where('notification_join_position', '<', $messagePosition);

        if ($cursor !== null) {
            $query->where('id', '>', $this->keys->bind($space, $cursor));
        }

        return $query->orderBy('id')->limit(101)->get(['id', 'actor_type', 'actor_id', 'left_at', 'notifications', 'notification_join_position']);
    }

    public function notificationSeat(string $memberId, string $channelId, ActorRef $actor, ?string $space = null): ?stdClass
    {
        $resolved = $this->spaces->get($space ?? 'default');

        return $this->transactions->connection($resolved->spaceId())->table($resolved->table('members'))
            ->where('id', $this->keys->bind($space, $memberId))->where('channel_id', $this->keys->bind($space, $channelId))->where('actor_type', $actor->type)->where('actor_id', $actor->id)
            ->first(['left_at', 'notifications', 'notification_join_position']);
    }

    /**
     * Restrict a channel query to rows the actor currently occupies without
     * plucking membership ids into PHP.
     *
     * @param  Builder<Channel>  $query
     */
    private function restrictToMemberChannels(Builder $query, ActorRef $userId, ?string $space): void
    {
        $channel = $this->channel(space: $space);
        $member = $this->member(space: $space);
        $channelsTable = $channel->getTable();
        $membersTable = $member->getTable();
        $key = $channel->getKeyName();

        $query->whereExists(function (\Illuminate\Database\Query\Builder $sub) use ($channelsTable, $membersTable, $key, $userId): void {
            $sub->selectRaw('1')
                ->from($membersTable)
                ->whereColumn("{$membersTable}.channel_id", "{$channelsTable}.{$key}")
                ->where("{$membersTable}.actor_type", $userId->type)->where("{$membersTable}.actor_id", $userId->id)
                ->whereNull("{$membersTable}.left_at");
        });
    }

    private function channel(?string $space): Channel
    {
        $channel = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'channel');
        assert($channel instanceof Channel);

        return $channel;
    }

    private function member(?string $space): ChannelMember
    {
        $member = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'member');
        assert($member instanceof ChannelMember);

        return $member;
    }

    private function message(?string $space): Message
    {
        $message = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'message');
        assert($message instanceof Message);

        return $message;
    }
}
