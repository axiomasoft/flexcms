<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Contract\PaginationQuery;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Persistence\SpaceBoundModel;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\KeyShape;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Eloquent-backed mention read/store, resolved space-aware. The model
 * class comes from the space's model map, so rows always land in the right
 * schema. Opens no transactions and dispatches no events — the write runs inside
 * the send pipeline's surrounding transaction.
 */
#[Internal]
final readonly class EloquentMentionRepository implements MentionRepository
{
    public function __construct(
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SpaceRegistry $spaces,
    ) {}

    public function storeForMessage(string $messageId, array $userIds, ?string $space = null): void
    {
        if ($userIds === []) {
            return;
        }

        $model = $this->query(space: $space);
        $resolved = $this->spaces->get($space ?? 'default');
        $strategyKey = $resolved->idStrategyKey();
        $strategy = IdStrategy::from($strategyKey);
        $messageKey = KeyShape::bind($strategyKey, $messageId);
        $now = now();
        $rows = [];
        $seen = [];

        foreach ($userIds as $userId) {
            $dedupe = $userId->type."\0".$userId->id;

            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;
            $row = [
                'message_id' => $messageKey,
                'actor_type' => $userId->type,
                'actor_id' => $userId->id,
                'created_at' => $now,
            ];

            if ($strategy !== IdStrategy::Bigint) {
                $row[$model->getKeyName()] = $strategy === IdStrategy::Ulid ? (string) Str::ulid() : (string) Str::uuid7();
            }
            $rows[] = $row;
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $model->newQuery()->toBase()->insertOrIgnore($chunk);
        }
    }

    public function forUser(
        ActorRef $userId,
        ?string $cursor = null,
        int $limit = 50,
        ?string $space = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator {
        $limit = PaginationQuery::limitsForSpace($this->pagination, $this->spaces->get($space ?? 'default'))->clamp($limit);

        $model = $this->query(space: $space);

        return $model->newQuery()
            ->where('actor_type', $userId->type)->where('actor_id', $userId->id)
            ->whereIn('message_id', $this->visibleMessageIds(userId: $userId, space: $space, channelIds: $channelIds))
            ->with('message')
            ->latest('created_at')
            ->orderByDesc($model->getKeyName())
            ->cursorPaginate(
                perPage: $limit,
                cursor: $cursor ?? '',
            );
    }

    /**
     * A fresh model instance of the space's bound mention class. Resolving the
     * class through the space registry (not a hardcoded::class) is what makes
     * every operation honour the per-space table/model map.
     */
    /**
     * The messages of the channels the actor may view — $channelIds, else the channels where it holds an active seat
     * and that are not deleted — as a subquery, so the inbox is bounded in SQL and its cursor stays exact. Deleted,
     * pending and hidden messages are absent, as in history.
     *
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds
     * @return Builder<Message>
     */
    private function visibleMessageIds(ActorRef $userId, ?string $space, Builder|array|null $channelIds): Builder
    {
        $resolved = $this->spaces->get($space ?? 'default');
        /** @var class-string<Message> $messageClass */
        $messageClass = $resolved->model('message');
        $message = new $messageClass;
        $message->setConnection($this->transactions->connection($resolved->spaceId())->getName());
        $message->setTable($resolved->table('messages'));

        $visible = $message->newQuery()->select($message->getKeyName());
        MessageVisibility::forActor($userId, SpaceId::from($space ?? 'default'))->constrain($visible);
        resolve(ChannelListingScope::class)->constrain(
            $visible->getQuery(), SpaceId::from($space ?? 'default'), $userId,
            new ChannelReference($message->getTable()),
        );

        if (is_array($channelIds)) {
            $strategy = $resolved->idStrategyKey();
            $visible->whereIn('channel_id', array_map(
                static fn (string $id): string|int => KeyShape::bind($strategy, $id),
                $channelIds,
            ));
        } elseif ($channelIds instanceof Builder) {
            $visible->whereIn('channel_id', $channelIds);
        }

        return $visible;
    }

    private function query(?string $space): Mention
    {
        $mention = SpaceBoundModel::make($this->spaces, $this->transactions, $space, 'mention');
        assert($mention instanceof Mention);

        return $mention;
    }
}
