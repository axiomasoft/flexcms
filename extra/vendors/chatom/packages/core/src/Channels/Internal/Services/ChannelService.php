<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\Services\AuditIdFactory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Exceptions\ChannelTransitionException;
use Chatom\Channels\Exceptions\DirectChannelsUnsupportedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Channels\Internal\Data\ChannelTransitionResult;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\OpenDirectInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Internal\Pipeline\DirectChannels;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\MembershipTransitionException;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Members\Internal\Data\MembershipTransitionResult;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * The thin orchestration point for channel and membership lifecycle. All
 * persistence runs through the space-aware ChannelRepository; this
 * service only sequences the row work inside a transaction and dispatches the
 * domain events. No queries or where-chains live here — those are the
 * repository's job.
 *
 * Direct (1:1) channels are deterministic: the channel id is a stable hash
 * of the sorted member pair, so direct() is an idempotent get-or-create and
 * there is exactly one canonical DM per pair. Direct channels are frozen (no
 * membership churn).
 */
#[Internal]
final readonly class ChannelService
{
    public function __construct(
        private OperationRunner $runner,
        private OperationStarts $starts,
        private DirectChannels $directChannels,
        private ChannelRepository $channels,
        private SpaceRegistry $spaces,
        private ActorDirectory $actors,
        private AuditIdFactory $auditIds,
        private SpaceTransactions $transactions,
        private AuditIntents $audits,
    ) {}

    /**
     * Create a channel and seat its initial roster (the creator as Owner, the
     * supplied memberIds as Members), then fire ChannelCreated and one MemberAdded
     * per seated member. Persistence is one transaction; the events fire AFTER it
     * commits, so a failing listener can never roll back the channel.
     */
    public function create(CreateChannelInput $data): Channel
    {
        $space = $this->space($data->space);
        $run = $this->runner->run($this->starts->for(operation: 'channel.create', space: $space, actor: $data->createdBy, command: $data, channelType: $data->type));
        $channel = $run->get(TransitionOutcome::class)->result;
        assert($channel instanceof Channel);

        return $channel;
    }

    /**
     * The canonical direct (1:1) channel for two actors, get-or-create. The id is
     * deterministic from the sorted member pair, so concurrent or
     * repeated calls converge on one frozen channel. Both actors are seated.
     *
     * storage constraint — uuid-only: the deterministic id is a UUIDv5 hash, which
     * needs a uuid key column. On a space whose id strategy is bigint or ulid this
     * is impossible (the hash would collide to id=0 or fail the ulid format), so
     * direct() fails fast with DirectChannelsUnsupportedException. The default
     * space is uuid7, so direct() works out of the box there.
     *
     * Persistence runs in one transaction; ChannelCreated and MemberAdded fire
     * AFTER it commits — a failing listener can never roll back the channel.
     *
     * @throws DirectChannelsUnsupportedException when the space is not uuid-keyed
     */
    public function direct(Actor $a, Actor $b, ?string $space = null): Channel
    {
        $target = $this->space($space);
        $this->directChannels->assertSupported($target);
        $channelId = $this->directChannels->id($a, $b);
        $existing = $this->channels->findDirectChannel(channelId: $channelId, space: $space);

        if ($existing instanceof Channel) {
            return $existing;
        }

        try {
            $run = $this->runner->run($this->starts->for(operation: 'channel.open-direct', space: $target, actor: $a, command: new OpenDirectInput(first: $a, second: $b, space: $target->getId()), channelType: 'direct'));
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->channels->findDirectChannel(channelId: $channelId, space: $space);

            if (! $existing instanceof Channel) {
                throw $exception;
            }

            return $existing;
        }
        $channel = $run->get(TransitionOutcome::class)->result;
        assert($channel instanceof Channel);

        return $channel;
    }

    /**
     * A channel by key within a space, or null when absent.
     */
    public function find(string $id, ?string $space = null): ?Channel
    {
        return $this->channels->find(id: $id, space: $space);
    }

    /**
     * Cursor-paginated channels the actor belongs to (cursor-only),
     * newest-activity first and space-aware.
     *
     * @return CursorPaginator<int, Channel>
     */
    public function query(Actor $actor, QueryChannelsInput $criteria): CursorPaginator
    {
        return $this->channels->paginateForUser(
            userId: $this->actors->refOf($actor),
            type: $criteria->type,
            includeArchived: $criteria->includeArchived,
            cursor: $criteria->cursor,
            limit: $criteria->limit,
            space: $criteria->space,
            channelIds: $criteria->channelIds,
        );
    }

    /**
     * Apply a partial update to a channel's mutable attributes and fire
     * ChannelUpdated.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Channel $channel, array $attributes, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation(
            channel: $channel,
            actor: $actor,
            expectedRevision: $expectedRevision,
            operation: 'update',
            attributes: $attributes,
        );

        return $this->finishChannelMutation($channel, $result);
    }

    /**
     * Add (or reactivate) an actor as a member and fire MemberAdded after the row
     * is persisted.
     */
    public function addMember(
        Channel $channel,
        Actor $actor,
        MemberRole $role = MemberRole::Member,
        ?Actor $caller = null,
    ): ChannelMember {
        $caller ??= $actor;

        $result = $this->runMembershipMutation($channel, 'member.add', $actor, $caller, role: $role);

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
        );
    }

    /**
     * Soft-remove an actor's membership (left_at) and fire MemberRemoved.
     */
    public function removeMember(Channel $channel, Actor $actor, ?Actor $caller = null): void
    {
        $caller ??= $actor;
        $result = $this->runMembershipMutation($channel, 'member.remove', $actor, $caller);

        if ($result->code !== MembershipTransitionCode::Created) {
            $this->auditAttempt($channel, $caller, AuditAction::Remove,
                ['channel_id' => Values::string($channel->getKey()), 'member_id' => $actor->getChatomId(), 'action' => 'remove'], $result->code->value);
        }

        if ($result->member instanceof ChannelMember || $result->code !== MembershipTransitionCode::Unchanged) {
            $this->finishMembershipMutation(
                channel: $channel,
                result: $result,
            );
        }
    }

    /**
     * Change an actor's role in a channel and fire MemberRoleChanged with the
     * previous role.
     */
    public function updateRole(
        Channel $channel,
        Actor $actor,
        MemberRole $role,
        int $expectedRevision,
        ?Actor $caller = null,
    ): ChannelMember {
        $caller ??= $actor;
        $result = $this->runMembershipMutation($channel, 'member.change-role', $actor, $caller, role: $role, expectedRevision: $expectedRevision);

        if ($result->code !== MembershipTransitionCode::Created) {
            $this->auditAttempt($channel, $caller, AuditAction::Role,
                ['channel_id' => Values::string($channel->getKey()), 'member_id' => $actor->getChatomId(), 'role' => $role->value,
                    'previous_role' => $result->previousRole?->value], $result->code->value);
        }

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
        );
    }

    /**
     * Mute an actor in a channel until the given time (null = indefinitely).
     */
    public function mute(
        Channel $channel,
        Actor $actor,
        ?DateTimeInterface $until = null,
        ?Actor $caller = null,
    ): ChannelMember {
        $caller ??= $actor;

        $result = $this->runMembershipMutation($channel, 'member.mute', $actor, $caller, until: $until);

        return $this->finishMembershipMutation(
            channel: $channel,
            result: $result,
        );
    }

    /**
     * Clear an actor's mute in a channel.
     */
    public function unmute(Channel $channel, Actor $actor, ?Actor $caller = null): ChannelMember
    {
        $result = $this->runMembershipMutation($channel, 'member.unmute', $actor, $caller ?? $actor);

        return $this->finishMembershipMutation(channel: $channel, result: $result);
    }

    /**
     * Archive a channel (soft, via archived_at) and fire ChannelArchived.
     */
    public function archive(Channel $channel, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'archive');

        return $this->finishChannelMutation($channel, $result);
    }

    /**
     * Unarchive a channel (clears archived_at) and fire ChannelArchived(false).
     */
    public function unarchive(Channel $channel, Actor $actor, int $expectedRevision): Channel
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'unarchive');

        return $this->finishChannelMutation($channel, $result);
    }

    /**
     * Soft-delete a channel.
     */
    public function delete(Channel $channel, Actor $actor, int $expectedRevision): void
    {
        $result = $this->channelMutation($channel, $actor, $expectedRevision, 'delete');

        if ($result->code !== ChannelTransitionCode::Created) {
            $this->auditAttempt($channel, $actor, AuditAction::Remove,
                ['channel_id' => Values::string($channel->getKey()), 'action' => 'delete'], $result->code->value);
        }
        $deleted = $this->finishChannelMutation($channel, $result);
        $channel->setRawAttributes($deleted->getAttributes(), true);
    }

    /** @param array<string, mixed> $attributes */
    private function channelMutation(Channel $channel, Actor $actor, int $expectedRevision, string $operation, array $attributes = []): ChannelTransitionResult
    {
        $space = $this->space($this->spaceOf($channel));
        $run = $this->runner->run($this->starts->for(operation: 'channel.'.$operation, space: $space, actor: $actor, command: new ChannelTransitionInput(channelId: Values::string($channel->getKey()), space: $space->getId(), actor: $actor, expectedRevision: $expectedRevision, attributes: $attributes), channelType: $channel->type));
        $result = $run->get(TransitionOutcome::class)->result;
        assert($result instanceof ChannelTransitionResult);

        return $result;
    }

    /** Refusal/no-op attempts are separate local audit actions after the domain transaction, never a remote call.
     * @param  array<string, scalar|null>  $target
     */
    private function auditAttempt(Channel $channel, Actor $actor, AuditAction $action, array $target, string $outcome): void
    {
        $space = $this->space($this->spaceOf($channel))->spaceId();
        $intent = new AuditIntent($this->auditIds->generate(), $space, $action,
            $this->actors->refOf($actor), $target, $outcome, new DateTimeImmutable);
        $work = fn (): AuditId => $this->audits->record($intent);
        $this->transactions->connection($space)->transactionLevel() > 0 ? $work() : $this->transactions->run($space, $work);
    }

    private function runMembershipMutation(Channel $channel, string $operation, Actor $member, Actor $caller, ?MemberRole $role = null, ?DateTimeInterface $until = null, ?int $expectedRevision = null): MembershipTransitionResult
    {
        $space = $this->space($this->spaceOf($channel));

        try {
            $run = $this->runner->run($this->starts->for(operation: $operation, space: $space, actor: $caller, command: new MembershipInput(channelId: Values::string($channel->getKey()), space: $space->getId(), member: $member, caller: $caller, role: $role, until: $until, expectedRevision: $expectedRevision), channelType: $channel->type));
        } catch (ActionNotAllowedException) {
            // Preserve the rejected outcome for the service's audit and existing finisher.
            return MembershipTransitionResult::rejected(MembershipTransitionCode::Unauthorized);
        }
        $result = $run->get(TransitionOutcome::class)->result;
        assert($result instanceof MembershipTransitionResult);

        return $result;
    }

    private function finishChannelMutation(Channel $channel, ChannelTransitionResult $result): Channel
    {
        if ($result->code === ChannelTransitionCode::StaleRevision || $result->code === ChannelTransitionCode::InvalidIntent) {
            throw ChannelTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: 'Channel ['.Values::string($channel->getKey())."] transition was rejected [{$result->code->value}].",
            );
        }

        return $result->channel ?? throw new RuntimeException('Channel ['.Values::string($channel->getKey()).'] transition finished without a row.');
    }

    private function finishMembershipMutation(
        Channel $channel,
        MembershipTransitionResult $result,
    ): ChannelMember {
        if ($result->code === MembershipTransitionCode::Unauthorized) {
            throw ActionNotAllowedException::forMessage(
                'Actor may not change membership on channel ['.Values::string($channel->getKey()).'].',
            );
        }

        if (in_array($result->code, [MembershipTransitionCode::InvalidIntent, MembershipTransitionCode::Frozen, MembershipTransitionCode::StaleRevision], true)) {
            throw MembershipTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: 'Membership transition on channel ['.Values::string($channel->getKey())."] was rejected [{$result->code->value}].",
            );
        }

        if (! $result->member instanceof ChannelMember) {
            throw new RuntimeException(
                'Membership transition on channel ['.Values::string($channel->getKey()).'] finished without a member row.',
            );
        }

        return $result->member;
    }

    private function space(?string $spaceId): Space
    {
        return $this->spaces->get($spaceId ?? 'default');
    }

    /**
     * The space a channel lives on, read from its discriminator column (null for
     * the default space, matching the repository's null-resolves-default rule).
     */
    private function spaceOf(Channel $channel): string
    {
        return $channel->chatomSpaceId();
    }
}
