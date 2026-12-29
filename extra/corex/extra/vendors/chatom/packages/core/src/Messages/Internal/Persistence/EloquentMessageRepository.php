<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use BackedEnum;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Data\MessageMutationResult;
use Chatom\Operations\Internal\Data\MessageTransitionContext;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\Persistence\SpaceKeyBinder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Eloquent-backed message store/read, resolved space-aware. The model
 * class comes from the space's model map (a per-space subclass on its own tables,
 * or the shared default Message on chatom_*), so queries and inserts always land
 * in the right schema. Opens no transactions and dispatches no events — that is
 * the Action/Service layer's job.
 */
#[Internal]
final readonly class EloquentMessageRepository implements MessageRepository
{
    /**
     * History window, in pages: a cursor page reads positions within this many page lengths of the cursor first.
     * Four tolerates three of four positions being pending or hidden before the unbounded query runs.
     */
    private const int HISTORY_WINDOW_FACTOR = 4;

    /** Ancestors followed through parent_id before the walk falls back to a stored thread root; bounds the walk. */
    private const int MAX_THREAD_DEPTH = 64;

    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
        private SpaceKeyBinder $keys,
        private ChannelRepository $channels,
        private MessageHides $hides,
    ) {}

    public function create(array $attributes, ?string $space = null, ?Channel $lockedChannel = null): Message
    {
        $channelId = Values::string($attributes['channel_id'] ?? '');

        if ($channelId === '') {
            throw ChannelNotFoundException::forMessage('Message create requires channel_id.');
        }

        $channel = $lockedChannel ?? $this->channels->lockChannelForSend(channelId: $channelId, space: $space);

        if (Values::string($channel->getKey()) !== $channelId || $channel->getConnectionName() !== $this->spaces->get($space ?? 'default')->connectionName()) {
            throw new LogicException('A persisted message requires its own locked channel and connection.');
        }
        $next = Values::integer($channel->getAttribute('next_message_position')) + 1;

        $message = $this->query(space: $space);
        $message->fill(array_replace($attributes, [
            'channel_id' => $this->keys->bind($space, $channelId),
            'position' => $next,
            'position_source' => PositionSource::Commit,
            'revision' => 1,
        ]));
        $message->save();

        // The new position is above every committed one (allocated under the channel lock), so a shown message is
        // the channel's latest by construction: one UPDATE advances the counter and the activity projection. A
        // message the stream withholds (pending) moves only the counter: its time is not the channel's activity.
        $channel->forceFill([
            'next_message_position' => $next,
            ...(MessageVisibility::stream()->shows($message) ? [
                'last_message_id' => $this->keys->bind($space, Values::string($message->getKey())),
                'last_message_at' => $message->getAttribute('created_at') ?? now(),
            ] : []),
        ])->save();

        return $message;
    }

    public function find(string $id, ?string $space = null): ?Message
    {
        if (! $this->keys->wellFormed(id: $id, space: $space)) {
            return null;
        }

        $model = $this->query(space: $space);

        return $model->newQuery()->where($model->getKeyName(), $this->keys->bind($space, $id))->first();
    }

    public function findWithTrashed(string $id, ?string $space = null): ?Message
    {
        if (! $this->keys->wellFormed(id: $id, space: $space)) {
            return null;
        }

        $model = $this->query(space: $space);

        return $model->newQuery()->withTrashed()->where($model->getKeyName(), $this->keys->bind($space, $id))->first();
    }

    public function threadRootOf(Message $reply, ?string $space = null): ?string
    {
        $channelId = Values::string($reply->channel_id);
        $seen = [Values::string($reply->getKey()) => true];
        $parentId = $reply->parent_id;
        $ancestor = null;

        for ($depth = 0; $parentId !== null && $depth < self::MAX_THREAD_DEPTH; $depth++) {
            $id = Values::string($parentId);

            if (isset($seen[$id])) {
                return null;
            }

            $seen[$id] = true;
            $ancestor = $this->findWithTrashed(id: $id, space: $space);

            if (! $ancestor instanceof Message || Values::string($ancestor->channel_id) !== $channelId) {
                return null;
            }

            if ($ancestor->parent_id === null) {
                return $id;
            }

            $parentId = $ancestor->parent_id;
        }

        if (! $ancestor instanceof Message || isset($seen[Values::string($parentId)])) {
            return null;
        }

        // Past the walk budget the send path has carried the root down as a stored value: take the last ancestor's,
        // when it names a top-level message of the same channel, so a deep healthy thread stays derivable.
        return $this->storedRoot(ancestor: $ancestor, channelId: $channelId, space: $space);
    }

    private function storedRoot(Message $ancestor, string $channelId, ?string $space): ?string
    {
        if ($ancestor->thread_root_id === null) {
            return null;
        }

        $root = $this->findWithTrashed(id: Values::string($ancestor->thread_root_id), space: $space);

        return $root instanceof Message && $root->parent_id === null && Values::string($root->channel_id) === $channelId
            ? Values::string($root->getKey())
            : null;
    }

    public function findByClientMessageId(
        string $channelId,
        string $clientMessageId,
        ?string $space = null,
        ?ActorRef $senderId = null,
    ): ?Message {
        // The unique key still holds a soft-deleted client id. Slow-mode retry must see that row.
        $query = $this->query(space: $space)->newQuery()
            ->withTrashed()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('client_message_id', $clientMessageId);

        if ($senderId instanceof ActorRef) {
            $query->where('sender_type', $senderId->type)->where('sender_id', $senderId->id);
        }

        return $query->first();
    }

    public function update(Message $message, array $attributes): Message
    {
        $message->fill($attributes);
        $message->save();

        return $message;
    }

    public function softDelete(Message $message): void
    {
        $message->delete();
    }

    public function lockCurrent(Message $message, bool $shared = false): ?Message
    {
        $query = $message->newQuery()->withTrashed()->where(
            $message->getKeyName(),
            $this->keys->bind($message->chatomSpaceId(), Values::string($message->getKey())),
        );

        return ($shared ? $query->sharedLock() : $query->lockForUpdate())->first();
    }

    public function lockInChannel(string $channelId, string $messageId, string $space): ?Message
    {
        $message = $this->query(space: $space);

        return $message->newQuery()->withTrashed()->where($message->getKeyName(), $this->keys->bind($space, $messageId))
            ->where('channel_id', $this->keys->bind($space, $channelId))->lockForUpdate()->first();
    }

    public function lockMessageTransition(
        string $channelId,
        string $messageId,
        ?string $space = null,
        ?Channel $lockedChannel = null,
    ): MessageTransitionContext {
        if ($lockedChannel instanceof Channel && (Values::string($lockedChannel->getKey()) !== $channelId || $lockedChannel->getConnectionName() !== $this->spaces->get($space ?? 'default')->connectionName())) {
            throw new LogicException('A locked message transition requires its own locked channel and connection.');
        }
        $channel = $lockedChannel ?? $this->channels->lockChannelForSend(channelId: $channelId, space: $space);
        $model = $this->query(space: $space);
        $message = $model->newQuery()
            ->withTrashed()
            ->where($model->getKeyName(), $this->keys->bind($space, $messageId))
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first();

        return new MessageTransitionContext(
            channel: $channel,
            message: $message,
            space: $space,
        );
    }

    public function transitionMessageUpdate(
        MessageTransitionContext $context,
        array $attributes,
        int $expectedRevision,
    ): MessageMutationResult {
        $message = $context->message;

        if (! $message instanceof Message || $message->trashed()) {
            return MessageMutationResult::rejected(MessageTransitionCode::InvalidIntent);
        }

        if ($message->revision !== $expectedRevision) {
            return MessageMutationResult::rejected(MessageTransitionCode::StaleRevision);
        }

        if ($this->alreadyMatches(message: $message, attributes: $attributes)) {
            return MessageMutationResult::unchanged($message);
        }
        $shown = MessageVisibility::stream()->shows($message);

        $message->forceFill(array_replace($attributes, ['revision' => $expectedRevision + 1]));
        $dirty = $message->getDirty();
        $payload = $dirty !== [] ? $dirty : ['revision' => $expectedRevision + 1];
        $payload['updated_at'] = $message->freshTimestampString();

        $updated = $message->newQuery()
            ->where($message->getKeyName(), $this->keys->bind($context->space, Values::string($message->getKey())))
            ->where('revision', $expectedRevision)
            ->toBase()
            ->update($payload);

        if ($updated !== 1) {
            return MessageMutationResult::rejected(MessageTransitionCode::StaleRevision);
        }
        $fresh = $message->fresh() ?? $message;

        // A message that joins or leaves the stream changes the channel's latest shown message.
        if ($shown !== MessageVisibility::stream()->shows($fresh)) {
            $this->refreshActivity($context, $fresh);
        }

        return MessageMutationResult::created($fresh);
    }

    public function transitionMessageDelete(MessageTransitionContext $context, int $expectedRevision): MessageMutationResult
    {
        $message = $context->message;

        if (! $message instanceof Message) {
            return MessageMutationResult::rejected(MessageTransitionCode::InvalidIntent);
        }

        if ($message->trashed()) {
            return MessageMutationResult::unchanged($message);
        }

        if ($message->revision !== $expectedRevision) {
            return MessageMutationResult::rejected(MessageTransitionCode::StaleRevision);
        }
        $shown = MessageVisibility::stream()->shows($message);

        $updated = $message->newQuery()
            ->where($message->getKeyName(), $this->keys->bind($context->space, Values::string($message->getKey())))
            ->where('revision', $expectedRevision)
            ->whereNull('deleted_at')
            ->update([
                'body' => null,
                'content' => null,
                'deleted_at' => now(),
                'revision' => $expectedRevision + 1,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return MessageMutationResult::rejected(MessageTransitionCode::StaleRevision);
        }

        $deleted = $message->newQuery()->withTrashed()->where(
            $message->getKeyName(),
            $this->keys->bind($context->space, Values::string($message->getKey())),
        )->first() ?? $message;

        // A deleted message that was the channel's latest changes the channel's activity; non-tail deletes do not.
        $lastMessageId = $context->channel->getAttribute('last_message_id');
        if ($shown && ($lastMessageId === null || Values::string($lastMessageId) === Values::string($deleted->getKey()))) {
            $this->refreshActivity($context, $deleted);
        }

        return MessageMutationResult::created($deleted);
    }

    /**
     * The channel's activity (last message and its time) is the latest message the stream shows, so a message that
     * leaves or rejoins the stream, or is deleted, recomputes it in the transition's own transaction on the channel row
     * the transition holds locked. A channel with none shown is as active as it was created.
     */
    private function refreshActivity(MessageTransitionContext $context, Message $changed): void
    {
        $query = $changed->newQuery()->where('channel_id', $this->keys->bind($context->space, Values::string($changed->channel_id)));
        $query->getQuery()->where('position_source', PositionSource::Commit->value);
        MessageVisibility::stream()->constrain($query);
        $latest = $query->orderByDesc('position')->orderByDesc($changed->getKeyName())->first();
        $channel = $context->channel;

        $channel->newQuery()->where($channel->getKeyName(), $this->keys->bind($context->space, Values::string($channel->getKey())))->update([
            'last_message_id' => $latest instanceof Message ? $this->keys->bind($context->space, Values::string($latest->getKey())) : null,
            'last_message_at' => $latest instanceof Message ? $latest->getAttribute('created_at') : $channel->getAttribute('created_at'),
        ]);
        $channel->forceFill([
            'last_message_id' => $latest instanceof Message ? Values::string($latest->getKey()) : null,
            'last_message_at' => $latest instanceof Message ? $latest->getAttribute('created_at') : $channel->getAttribute('created_at'),
        ])->syncOriginal();
    }

    public function getHistory(string $channelId, ?string $cursor = null, int $limit = 50, ?string $space = null, ?ActorRef $viewer = null): CursorPaginator
    {
        $limit = min($limit, PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->maxLimit);

        $model = $this->query(space: $space);

        $query = $model->newQuery()->where('channel_id', $this->keys->bind($space, $channelId));

        if ($viewer instanceof ActorRef) {
            $this->hides->constrain($query, SpaceId::from($space ?? 'default'), $viewer, $model->getTable().'.id');
        }
        MessageVisibility::stream()->constrain($query);
        $query->orderByDesc('position')->orderByDesc($model->getKeyName());

        $decoded = $cursor !== null ? Cursor::fromEncoded($cursor) : null;

        if ($decoded === null) {
            // A null cursor lets Laravel resolve an unrelated cursor from the host request.
            return $query->cursorPaginate(perPage: $limit, cursor: '');
        }

        $position = Values::integer($decoded->parameter('position'));
        $forward = $decoded->pointsToNextItems();
        // (channel_id, position) is unique, so the paginator's (position, id) keyset predicate implies this bound.
        // Stated on its own it bounds the index range scan at the cursor; the OR form alone made the planner walk the
        // index from the channel's newest message down to the cursor (25k entries in the middle of a 50k channel).
        $query->where('position', $forward ? '<=' : '>=', $position);

        // A one-sided bound is still not enough for MySQL with native prepared statements: it keeps the backward
        // `ref` scan from the newest message (about 90 ms at 25k deep). A closed window is a range on every driver.
        $span = ($limit + 1) * self::HISTORY_WINDOW_FACTOR;
        $edge = $forward ? $position - $span : $position + $span;
        $page = (clone $query)
            ->where('position', $forward ? '>' : '<', $edge)
            ->cursorPaginate(perPage: $limit, cursor: $decoded);

        // A full window answers the page. Fewer rows mean either the end of history or a window thinned out by
        // pending and hidden messages; positions start at 1, so a forward window reaching below 1 is the end. A backward
        // page has no such edge, so reaching the newest page costs one more (unbounded) query.
        $exhausted = $forward ? ! $page->hasMorePages() : $page->onFirstPage();

        if (! $exhausted || ($forward && $edge < 1)) {
            return $page;
        }

        return $query->cursorPaginate(perPage: $limit, cursor: $decoded);
    }

    public function latestInChannel(string $channelId, ?string $space = null): ?Message
    {
        $model = $this->query(space: $space);

        $query = $model->newQuery()->where('channel_id', $this->keys->bind($space, $channelId));
        MessageVisibility::stream()->constrain($query);

        return $query->orderByDesc('position')->orderByDesc($model->getKeyName())->first();
    }

    public function countUnread(
        string $channelId,
        ActorRef $readerId,
        ?int $afterPosition,
        ?string $space = null,
    ): int {
        $model = $this->query(space: $space);

        $query = $model->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where(fn ($query) => $query->where('sender_type', '!=', $readerId->type)->orWhere('sender_id', '!=', $readerId->id))
            ->where('silent', false);
        MessageVisibility::forActor($readerId, SpaceId::from($space ?? 'default'))->constrain($query);

        return $query->toBase()->where('position_source', PositionSource::Commit->value)
            ->when($afterPosition !== null, function ($query) use ($afterPosition): void {
                $query->where('position', '>', $afterPosition);
            })
            ->count();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function alreadyMatches(Message $message, array $attributes): bool
    {
        foreach ($attributes as $key => $value) {
            $current = $message->getAttribute($key);
            $current = $current instanceof BackedEnum ? $current->value : $current;
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (is_array($value) && is_array($current)) {
                if (($value <=> $current) !== 0) {
                    return false;
                }

                continue;
            }

            if (($current <=> $value) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * A fresh model instance of the space's bound message class. Resolving the
     * class through the space registry (not a hardcoded::class) is what makes
     * every operation honour the per-space table/model map.
     */
    private function query(?string $space): Message
    {
        $message = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'message');
        assert($message instanceof Message);

        return $message;
    }
}
