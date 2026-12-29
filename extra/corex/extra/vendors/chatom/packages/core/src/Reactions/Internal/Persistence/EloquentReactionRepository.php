<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Data\ReactionTransitionContext;
use Chatom\Reactions\Internal\Data\ReactionTransitionResult;
use Chatom\Reactions\Internal\Enums\ReactionTransitionCode;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\Persistence\SpaceKeyBinder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\SqliteUniqueColumns;
use Chatom\Support\Internal\Values;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * Eloquent-backed reaction store/read, resolved space-aware. The model
 * class comes from the space's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events.
 */
#[Internal]
final readonly class EloquentReactionRepository implements ReactionRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceRegistry $spaces,
        private SpaceKeyBinder $keys,
        private ChannelRepository $channels,
    ) {}

    public function lockReactionTransition(
        string $channelId,
        string $messageId,
        ActorRef $userId,
        string $emoji,
        ?string $space = null,
    ): ReactionTransitionContext {
        $channel = $this->channels->lockChannelForSend(channelId: $channelId, space: $space);

        $member = $this->member(space: $space)->newQuery()
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->lockForUpdate()
            ->first();

        $model = $this->message(space: $space);
        $message = $model->newQuery()
            ->where($model->getKeyName(), $this->keys->bind($space, $messageId))
            ->where('channel_id', $this->keys->bind($space, $channelId))
            ->lockForUpdate()
            ->first();

        $reaction = null;

        if ($message instanceof Message) {
            $reaction = $this->query(space: $space)->newQuery()
                ->where('message_id', $this->keys->bind($space, $messageId))
                ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
                ->where('emoji', $emoji)
                ->lockForUpdate()
                ->first();
        }

        return new ReactionTransitionContext(
            channel: $channel,
            member: $member,
            message: $message,
            reaction: $reaction,
            userId: $userId,
            emoji: $emoji,
            space: $space,
        );
    }

    public function transitionReactionAdd(ReactionTransitionContext $context): ReactionTransitionResult
    {
        if (! $context->message instanceof Message) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if ($context->message->trashed()) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if ($context->reaction instanceof Reaction) {
            return ReactionTransitionResult::unchanged($context->reaction);
        }

        $reaction = $this->query(space: $context->space);
        $reaction->fill([
            'message_id' => $this->keys->bind($context->space, Values::string($context->message->getKey())),
            'actor_type' => $context->userId->type, 'actor_id' => $context->userId->id,
            'emoji' => $context->emoji,
            'created_at' => now(),
        ]);

        try {
            // Nested transaction = savepoint: on PostgreSQL a unique violation
            // aborts the enclosing transaction, so the lookup below needs it.
            $this->transactions->run($this->spaces->get($context->space ?? 'default')->spaceId(), static fn (): bool => $reaction->save());
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isReactionIdentity($exception)) {
                throw $exception;
            }

            $existing = $this->query(space: $context->space)->newQuery()
                ->where('message_id', $this->keys->bind($context->space, Values::string($context->message->getKey())))
                ->where('actor_type', $context->userId->type)->where('actor_id', $context->userId->id)
                ->where('emoji', $context->emoji)
                ->first();

            return ReactionTransitionResult::unchanged($existing);
        }

        return ReactionTransitionResult::created($reaction);
    }

    public function transitionReactionRemove(ReactionTransitionContext $context): ReactionTransitionResult
    {
        if (! $context->message instanceof Message) {
            return ReactionTransitionResult::rejected(ReactionTransitionCode::InvalidIntent);
        }

        if (! $context->reaction instanceof Reaction) {
            return ReactionTransitionResult::unchanged();
        }

        $context->reaction->delete();

        return ReactionTransitionResult::created($context->reaction);
    }

    public function projectReactionSummary(ReactionTransitionContext $context): void
    {
        if (! $context->message instanceof Message) {
            return;
        }

        // Only a created transition reaches this projection. The message is already locked;
        // additions had no reaction, removals carry the deleted reaction from the lock context.
        $summary = $context->message->reaction_summary ?? [];
        $count = Values::integer($summary[$context->emoji] ?? 0) + ($context->reaction instanceof Reaction ? -1 : 1);

        if ($count > 0) {
            $summary[$context->emoji] = $count;
        } else {
            unset($summary[$context->emoji]);
        }
        ksort($summary);

        $context->message->forceFill([
            'reaction_summary' => $summary === [] ? null : $summary,
        ])->save();
    }

    public function forMessage(string $messageId, ?string $space = null): Collection
    {
        return $this->query(space: $space)->newQuery()
            ->where('message_id', $this->keys->bind($space, $messageId))
            ->get();
    }

    public function summaryFor(string $messageId, ?string $space = null): array
    {
        return Values::integers($this->query(space: $space)->newQuery()
            ->where('message_id', $this->keys->bind($space, $messageId))
            ->toBase()->selectRaw('emoji, count(*) as aggregate')
            ->groupBy('emoji')
            ->pluck('aggregate', 'emoji')
            ->all());
    }

    public function ownReactionsForViewer(array $messageIds, ActorRef $userId, ?string $space = null): array
    {
        $messageIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => $id, $messageIds),
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        $own = [];

        $bound = array_map(fn (string $id): string|int => $this->keys->bind($space, $id), $messageIds);
        $rows = $this->query(space: $space)->newQuery()
            ->whereIn('message_id', $bound)
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->get(['message_id', 'emoji']);

        foreach ($rows as $row) {
            /** @var Reaction $row */
            $own[Values::string($row->message_id)][] = Values::string($row->emoji);
        }

        return $own;
    }

    private function isReactionIdentity(UniqueConstraintViolationException $exception): bool
    {
        $columns = SqliteUniqueColumns::from($exception);

        if ($columns !== []) {
            sort($columns);

            return $columns === ['actor_id', 'actor_type', 'emoji', 'message_id'];
        }

        $message = strtolower($exception->getPrevious()?->getMessage() ?? $exception->getMessage());

        return str_contains($message, 'message_actor_emoji_unique')
            || (str_contains($message, 'message_id')
                && str_contains($message, 'actor_type')
                && str_contains($message, 'actor_id')
                && str_contains($message, 'emoji'));
    }

    /** A fresh model of the space's bound reaction class. */
    private function query(?string $space): Reaction
    {
        $reaction = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'reaction');
        assert($reaction instanceof Reaction);

        return $reaction;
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
