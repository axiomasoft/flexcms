<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Reads;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Persistence\MessageHides;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Packman\Attributes\Internal;

/**
 * The one rule of which messages a reader is shown, inside a channel the channel policy already lets that reader view.
 * A message is shown when it is not deleted and not withheld from the stream (MessageStatus::isHiddenFromStream:
 * pending, hidden). A moderator of its channel — an active member whose role is granted ChannelAction::DeleteAnyMessage
 * — is shown the withheld ones too. A deleted message is shown to nobody; its author has no exception either.
 *
 * Every read of a messages table whose rows, counts or ids reach a reader — a page, a lookup, a counter, a pointer, a
 * rank, a search hit — narrows through a value of this class (tests/Arch/MessageVisibilityTest fails on one that
 * does not). stream() is what every member is shown and the only scope of anything shared between readers: a
 * counter, a rank, a post number, a realtime fan-out, a listing across channels. It never shows too much, so it is
 * also the answer wherever a surface cannot tell who reads. Withheld messages are included only by forViewer(), which
 * decides the moderator exception for one reader in one channel, or decided(), for a decision already taken on rows
 * locked by a Reauthorize stage.
 */
#[Internal]
final readonly class ReadVisibilityRule
{
    private function __construct(public bool $includesWithheld, private ?ActorRef $viewer = null, private ?SpaceId $space = null) {}

    /** What every member of a channel is shown: messages that are neither deleted nor withheld. */
    public static function stream(): self
    {
        return new self(includesWithheld: false);
    }

    /** What $viewer is shown in $channel: the stream, plus its withheld messages when $viewer moderates $channel. */
    public static function forViewer(Actor $viewer, Channel $channel): self
    {
        $actor = resolve(ActorDirectory::class)->refOf($viewer);
        $space = SpaceId::from($channel->chatomSpaceId());

        return new self(includesWithheld: resolve(Authorizer::class)->can(
            actor: $actor,
            action: ChannelAction::DeleteAnyMessage,
            channel: ChannelId::from(Values::string($channel->getKey())),
            space: $space,
        ), viewer: $actor, space: $space);
    }

    /** A viewer's ordinary stream, without granting moderation visibility. */
    public static function forActor(ActorRef $viewer, SpaceId $space): self
    {
        return new self(includesWithheld: false, viewer: $viewer, space: $space);
    }

    /**
     * The visibility of a caller whose moderator right was decided on the channel and seat rows a Reauthorize stage
     * holds locked; a plain read there could see a snapshot older than the lock. Anywhere else use forViewer().
     */
    public static function decided(bool $moderator): self
    {
        return new self(includesWithheld: $moderator);
    }

    /**
     * Narrow a query over a messages table to the rows shown. $table qualifies the columns when the messages table is
     * joined or aliased. A status outside MessageStatus is not shown to a non-moderator.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>|QueryBuilder  $query
     */
    public function constrain(Builder|QueryBuilder $query, ?string $table = null): void
    {
        $prefix = $table === null ? '' : $table.'.';
        $query->whereNull($prefix.'deleted_at');

        if ($this->viewer instanceof ActorRef && $this->space instanceof SpaceId) {
            resolve(MessageHides::class)->constrain($query, $this->space, $this->viewer, $prefix.'id');
        }

        if (! $this->includesWithheld) {
            $query->whereIn($prefix.'status', $this->streamStatuses());
        }
    }

    /** Whether $message is shown. */
    public function shows(Message $message): bool
    {
        if ($message->trashed()) {
            return false;
        }

        if ($this->viewer instanceof ActorRef && $this->space instanceof SpaceId
            && resolve(MessageHides::class)->contains($this->space, Values::string($message->getKey()), $this->viewer)) {
            return false;
        }

        $status = $message->getAttribute('status');
        $status = $status instanceof MessageStatus ? $status : MessageStatus::tryFrom(is_string($status) ? $status : '');

        return $this->includesWithheld || ($status instanceof MessageStatus && ! $status->isHiddenFromStream());
    }

    /** Whether a message snapshot is shown in this visibility scope. */
    public function showsSnapshot(MessageSnapshot $snapshot): bool
    {
        return $this->includesWithheld || ! $snapshot->status->isHiddenFromStream();
    }

    /** @return list<string> */
    private function streamStatuses(): array
    {
        return SqlMessageListing::streamStatuses();
    }
}
