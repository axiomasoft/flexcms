<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Read-only evaluator of "may this actor do this action in this channel" — the
 * single place the membership + grant + mute/ban rules live (read-side, no
 * persistence, no Request). The AuthorizeSender pipe uses it for sending; the
 * ReactionService reuses canReact() so the reaction rule is not
 * duplicated.
 *
 * Reactions: adding a reaction requires BOTH the channel-type
 * `reactions` flag to be on AND the role to be granted ChannelAction::AddReaction
 * — checking only the grant would let reactions through on a type that disabled
 * them, and checking only the flag would ignore the role matrix.
 */
#[Internal]
final class SenderAuthorization
{
    /**
     * The decision frames open now, innermost last: the seats each frame holds locked, keyed by space, channel and
     * actor (null = no active seat). Only the runner (Reauthorize) and the receipt gate (replay) open a frame.
     *
     * @var list<array<string, ?ChannelMember>>
     */
    private array $frames = [];

    /** @var list<array<string, Channel>> */
    private array $channelFrames = [];

    /** Collaborators are resolved per call: one instance serves a whole request or job (scoped), while registries may be rebuilt. */
    public function __construct(private readonly Container $app) {}

    /**
     * The active membership of the actor, or null when they are not a member. Outside a decision frame a plain read;
     * inside one the seat the frame holds, locked on first use — so a policy, the Authorizer or a module that reads the
     * seat while an operation decides sees the same current row as the stage that decides.
     */
    public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
    {
        return $this->frames === []
            ? $this->channels()->memberOf(channelId: $channelId, userId: $userId, space: $space)
            : $this->lockedMemberOf(channelId: $channelId, userId: $userId, space: $space);
    }

    /**
     * The actor's active seat read with a lock, as committed now, and held by the open decision frame: Reauthorize and
     * a receipt replay decide on it. A plain read inside a transaction the host opened before could answer from that
     * transaction's snapshot (MySQL repeatable read) and miss a revoke, demotion or mute committed since. The frame is
     * opened after the operation's channel lock, so seats are locked last (channel, target rows, seats).
     *
     * @throws LogicException outside a decision frame
     */
    public function lockedMemberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
    {
        $frame = array_key_last($this->frames) ?? throw new LogicException('A locked seat read needs an open decision frame (Reauthorize or a receipt replay).');
        $key = $this->frameKey($space, $channelId, $userId->type, $userId->id);

        foreach (array_reverse($this->frames) as $held) {
            if (array_key_exists($key, $held)) {
                return $held[$key];
            }
        }

        return $this->frames[$frame][$key] = $this->channels()->lockActiveMember(channelId: $channelId, userId: $userId, space: $space);
    }

    /**
     * Run $work in a decision frame: the runner wraps the Reauthorize phase in one and the receipt gate a replay, so
     * every seat read there is a read of a seat the frame holds locked. Frames nest (an operation inside another
     * one's transaction); a seat an outer frame holds stays locked and current for the inner one.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function deciding(Closure $work): mixed
    {
        $this->frames[] = [];

        try {
            return $work();
        } finally {
            array_pop($this->frames);
        }
    }

    /** Reuse the actor seat acquired immediately after the channel, before target rows.
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function withLockedSeat(string $space, string $channel, ActorRef $actor, ?ChannelMember $member, Closure $work, ?Channel $lockedChannel = null): mixed
    {
        $this->channelFrames[] = $lockedChannel instanceof Channel ? [$this->frameKey($space, $channel) => $lockedChannel] : [];
        $this->frames[] = [$this->frameKey($space, $channel, $actor->type, $actor->id) => $member];

        try {
            return $work();
        } finally {
            array_pop($this->frames);
            array_pop($this->channelFrames);
        }
    }

    /**
     * One frame key for a null space and the default space. JSON parts cannot alias each other the way a pipe can.
     */
    private function frameKey(?string $space, string $channel, ?string $type = null, ?string $id = null): string
    {
        $parts = [$space ?? 'default', $channel];

        if ($type !== null) {
            $parts[] = $type;
            $parts[] = $id ?? '';
        }

        return json_encode($parts, JSON_THROW_ON_ERROR);
    }

    /** Reuse only a channel held by the live decision frame; ordinary reads remain fresh. */
    public function channelOf(string $channel, ?string $space = null): ?Channel
    {
        $key = $this->frameKey($space, $channel);
        foreach (array_reverse($this->channelFrames) as $held) {
            if (isset($held[$key])) {
                return $held[$key];
            }
        }

        return $this->channels()->findIncludingTrashed($channel, $space);
    }

    /**
     * Whether the member's role is granted the action by the channel type, and
     * the member is not currently muted. Membership itself is the caller's
     * precondition (a non-member has no ChannelMember to pass here).
     */
    public function allows(ChannelMember $member, GrantableAction $action, string $channelType): bool
    {
        if ($this->isMuted($member)) {
            return false;
        }

        return $this->definition($channelType)->allows(role: $member->channel_role, action: $action);
    }

    /**
     * Whether the member may add a reaction: BOTH the type-level reactions flag
     * AND the AddReaction grant must hold (and the member must not be muted).
     */
    public function canReact(ChannelMember $member, string $channelType): bool
    {
        if (! $this->definition($channelType)->reactions) {
            return false;
        }

        return $this->allows(member: $member, action: ChannelAction::AddReaction, channelType: $channelType);
    }

    /**
     * Whether the member may interact with an interactive extension (poll vote,
     * button press, …): the role must be granted ChannelAction::InteractWithExtension
     * and the member must not be muted. Reused by an ExtensionHandler so the
     * interaction rule is not duplicated per kind. Unlike reactions there
     * is no type-level on/off flag — an extension's presence in the document is the
     * opt-in, so only the grant gates it.
     */
    public function canInteract(ChannelMember $member, string $channelType): bool
    {
        return $this->allows(member: $member, action: ChannelAction::InteractWithExtension, channelType: $channelType);
    }

    /**
     * Archived channels are read-only for content writes: sends, edits, reactions and pins
     * answer 409 `channel_archived`. Reading, read receipts, message deletion, unarchive and
     * channel deletion stay open. Callers pass the channel row their lock stage holds, so a
     * write cannot commit after a concurrent archive.
     *
     * @throws ChannelArchivedException when the channel is archived
     */
    public function assertNotArchived(Channel $channel): void
    {
        if ($channel->archived_at !== null) {
            $channelId = Values::string($channel->getKey());

            throw ChannelArchivedException::forMessage("Chatom channel [{$channelId}] is archived.", ['channel_id' => $channelId]);
        }
    }

    /**
     * Whether the member is currently muted (muted_until in the future).
     */
    public function isMuted(ChannelMember $member): bool
    {
        $mutedUntil = $member->muted_until;

        return $mutedUntil instanceof Carbon && $mutedUntil->isFuture();
    }

    private function channels(): ChannelRepository
    {
        return $this->app->make(ChannelRepository::class);
    }

    private function definition(string $channelType): ChannelTypeDefinition
    {
        return $this->app->make(ChannelTypeRegistry::class)->get($channelType);
    }
}
