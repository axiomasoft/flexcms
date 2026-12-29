<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/** Forum-owned topic reads. Core supplies visibility predicates without returning a query or row. */
#[Internal]
final readonly class ForumTopicReadRepository
{
    public function __construct(private ChannelListingScope $visibility, private ForumSettings $settings) {}

    /**
     * Sentinel passed by the controller for a ?category=/?tag= slug that resolved to
     * nothing: it must yield an empty page, never a widened (unfiltered) one. It is
     * never bound as a real column value — category_id/channel_id are typed per the
     * configured id strategy (uuid/ulid/bigint), so a fixed placeholder string would
     * fail as invalid syntax on a strict column type (e.g. Postgres `uuid`) instead of
     * simply matching zero rows. list() intercepts it and applies an always-false
     * predicate instead of comparing the column to this string.
     */
    public const string NO_MATCH = '__chatom_forum_topics_no_match__';

    /**
     * The topic for a public slug, or null when absent. The canonical read key
     * for GET /forum/topics/{slug}.
     */
    public function findBySlug(string $slug): ?ForumTopic
    {
        return ForumTopic::query()->withSlug($slug)->first();
    }

    /**
     * The topic for its channel id (the topic's shared PK), or null when absent — the
     * existence check behind a topic subscription target, whose target_id is the
     * topic's channel id.
     */
    public function findByChannelId(string $channelId): ?ForumTopic
    {
        $topic = new ForumTopic;

        return $topic->acceptsChatomKey($channelId) ? $topic->newQuery()->whereKey($channelId)->first() : null;
    }

    /** @return Collection<int, ForumTopic> */
    public function lockOfChannel(string $channelId): Collection
    {
        return ForumTopic::query()->whereKey($channelId)->lockForUpdate()->get();
    }

    /**
     * The topic of a channel as a set of at most one — the batch a score recompute takes.
     *
     * @return Collection<int, ForumTopic>
     */
    public function ofChannel(string $channelId): Collection
    {
        $topic = $this->findByChannelId($channelId);

        return new Collection($topic instanceof ForumTopic ? [$topic] : []);
    }

    /**
     * Whether a slug is already taken — used by the slug-derivation step to keep
     * the unique constraint satisfied before insert.
     */
    public function slugExists(string $slug): bool
    {
        return ForumTopic::query()->withSlug($slug)->exists();
    }

    /**
     * All existing slugs that start with $prefix (used to allocate the first free numeric suffix in one query).
     *
     * @return list<string>
     */
    public function existingSlugsWithPrefix(string $prefix): array
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix);

        /** @var list<string> */
        return ForumTopic::query()
            ->toBase()
            ->whereRaw("slug LIKE ? ESCAPE '!'", [$escaped.'%'])
            ->pluck('slug')
            ->map(static fn (mixed $slug): string => is_string($slug) ? $slug : '')
            ->all();
    }

    /**
     * The cursor-paginated topic list behind GET /forum/topics. Optionally narrowed to
     * a category and/or a tag, and ordered by ?sort=hot|top|latest|new — or, when no
     * sort is given, by the UNCHANGED default (created_at DESC), so the pre-ranking
     * behaviour is preserved.
     *
     * Filtering by category/tag changes WHICH topics appear; it does NOT change
     * VISIBILITY — category-first security keeps the visibility decision on the
     * category ACL, and a tag never gates who may SEE a topic. The tags relation is
     * eager-loaded so the resource renders applied tags without an N+1.
     *
     * Every sort orders over REAL, non-null, cursor-addressable columns on
     * forum_topics (hot_score/top_score default 0, created_at NOT NULL) — or the joined
     * channels.last_message_at for latest — with channel_id (the PK) as the stable
     * tie-break, so the cursor is portable across PostgreSQL/MySQL/SQLite and never
     * skips or duplicates a row across pages. NEVER an orderByRaw or a SELECT alias as
     * the cursor key.
     *
     * @return CursorPaginator<int, ForumTopic>
     */
    public function list(
        ?string $categoryId = null,
        ?string $tagId = null,
        ?ForumFeedSort $sort = null,
        ?string $cursor = null,
        ?int $limit = null,
        ?ActorRef $viewer = null,
    ): CursorPaginator {
        $query = ForumTopic::query()->with('tags');

        if (! $viewer instanceof ActorRef) {
            $query->whereRaw('1 = 0');
        } else {
            $this->visibility->constrain($query->getQuery(), SpaceId::from($this->settings->space), $viewer, new ChannelReference($query->getModel()->getTable()));
        }

        if ($categoryId === self::NO_MATCH) {
            $query->whereRaw('1 = 0');
        } elseif ($categoryId !== null) {
            $query->inCategory($categoryId);
        }

        if ($tagId === self::NO_MATCH) {
            $query->whereRaw('1 = 0');
        } elseif ($tagId !== null) {
            $query->withTag($tagId);
        }

        $this->applySort(query: $query, sort: $sort);

        return $query->cursorPaginate(perPage: $limit ?? 20, cursor: $cursor ?? '');
    }

    /**
     * Order the feed by the requested sort over REAL, non-null, cursor-addressable
     * columns ON forum_topics, with channel_id (the PK) as a stable tie-break, so the
     * cursor is portable across PostgreSQL/MySQL/SQLite and never skips or duplicates a
     * row across pages. Absent/unknown sort keeps the current default (created_at DESC).
     *
     * latest deliberately orders by the topic's OWN updated_at rather than joining
     * channels.last_message_at: the cursor paginator reads the order-column value FROM
     * the result row to build the cursor, so a joined column that is not a plain
     * forum_topics attribute would need a SELECT alias — which is exactly the
     * PG/MySQL-breaking cursor key the plan forbids. updated_at is a real forum_topics
     * column that moves on every topic-row write (the needs_rerank flip on a new
     * post/vote, the rerank score write, accept), so it tracks activity while keeping
     * the cursor on a native column (plan §ranking sanctions "channels.last_message_at
     * OR topic updated_at").
     *
     * @param  Builder<ForumTopic>  $query
     */
    private function applySort(Builder $query, ?ForumFeedSort $sort): void
    {
        $topics = (new ForumTopic)->getTable();

        match ($sort) {
            ForumFeedSort::Hot => $query
                ->orderByDesc("{$topics}.hot_rank_key")
                ->orderByDesc("{$topics}.channel_id"),
            ForumFeedSort::Top => $query
                ->orderByDesc("{$topics}.top_rank_key")
                ->orderByDesc("{$topics}.channel_id"),
            ForumFeedSort::Latest => $query
                ->orderByDesc("{$topics}.updated_at")
                ->orderByDesc("{$topics}.channel_id"),
            default => $query
                ->orderByDesc("{$topics}.created_at")
                ->orderByDesc("{$topics}.channel_id"),
        };
    }
}
