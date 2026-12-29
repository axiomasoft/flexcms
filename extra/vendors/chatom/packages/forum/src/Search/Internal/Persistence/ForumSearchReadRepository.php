<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReference;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageMatch;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * Search Forum-owned documents with owner-issued message visibility before pagination.
 * Recent order is created_at DESC/message_id DESC. PostgreSQL relevance remains bounded
 * rank/date/id top-N; other engines use recent order. Facets never widen channel access,
 * and unknown category/tag IDs fail closed. Current snapshots supply snippets, while a
 * bounded viewer visibility batch masks accepted pointers and concurrently withheld content.
 */
#[Internal]
final readonly class ForumSearchReadRepository
{
    private const int MAX_REFILL_ROUNDS = 5;

    public function __construct(
        private MessageListingScope $visibility,
        private MessageSnapshotReader $messages,
        private ViewerMessageReader $viewers,
        private ForumSettings $forumSettings,
    ) {}

    /**
     * The cursor-paginated recent-sort search page (the DEFAULT). Applies the term match
     * (FTS on pgsql, LIKE elsewhere), the facets and the visibility filter, then orders
     * over the real cursor key (created_at DESC, message_id DESC) so paging is stable
     * across drivers and pages. Used for every non-relevance request AND for any
     * relevance request on a non-pgsql driver (relevance falls back to recent there).
     *
     * @return CursorPaginator<int, ForumSearchDocument>
     */
    public function paginate(ForumSearchQuery $query, ?string $cursor, int $limit): CursorPaginator
    {
        $document = (new ForumSearchDocument)->getTable();
        $builder = $this->baseQuery($query)
            ->orderByDesc("{$document}.created_at")
            ->orderByDesc("{$document}.message_id");
        $initial = $cursor === null ? null : Cursor::fromEncoded($cursor);
        $backwards = $initial?->pointsToPreviousItems() === true;
        // A null cursor would let Laravel resume an unrelated host request.
        $next = $initial ?? '';
        $items = [];
        $rounds = 0;
        do {
            $rounds++;
            $page = (clone $builder)->cursorPaginate(perPage: $limit + 1, cursor: $next);
            $visible = $this->projectCurrent(array_values($page->items()), $query);

            if ($backwards) {
                $visible = array_reverse($visible);
            }
            array_push($items, ...$visible);
            $next = $backwards ? $page->previousCursor() : $page->nextCursor();
        } while ($rounds < self::MAX_REFILL_ROUNDS && count($items) <= $limit && $next !== null);

        return new CursorPaginator(array_slice($items, 0, $limit + 1), $limit, $initial, $page->getOptions());
    }

    /**
     * The bounded relevance top-N (PostgreSQL only). Orders by ts_rank over the
     * tsvector, tie-broken by the same (created_at, message_id) key, and caps the result
     * — a relevance rank is a computed expression, not a cursor-addressable column, so it
     * is deliberately NOT cursor-paginated (plan: bounded top-N, cursor stays on recent).
     * The caller must only invoke this on pgsql; other drivers use paginate() instead.
     *
     * @return Collection<int, ForumSearchDocument>
     */
    public function relevanceTopN(ForumSearchQuery $query, int $limit = 20): Collection
    {
        $document = (new ForumSearchDocument)->getTable();

        $builder = $this->baseQuery($query)
            ->orderByRaw(
                "ts_rank(search_vector, plainto_tsquery('simple', ?)) DESC",
                [$query->term],
            )
            ->orderByDesc("{$document}.created_at")
            ->orderByDesc("{$document}.message_id");
        $limit = min(100, max(1, $limit));
        $offset = 0;
        $items = [];
        $rounds = 0;
        do {
            $rounds++;
            $batch = (clone $builder)->offset($offset)->limit($limit)->get();
            array_push($items, ...$this->projectCurrent(array_values($batch->all()), $query));
            $offset += $batch->count();
        } while ($rounds < self::MAX_REFILL_ROUNDS && count($items) < $limit && $batch->count() === $limit);

        return new Collection(array_slice($items, 0, $limit));
    }

    /**
     * Whether the connection can run the PostgreSQL full-text relevance path. Only pgsql
     * carries the generated tsvector + GIN index; every other driver stays on the LIKE
     * scan and the cursor-safe recent sort.
     */
    public function supportsRelevance(): bool
    {
        return $this->driver() === 'pgsql';
    }

    /**
     * The shared query: forum scope + term match + facets + visibility, WITHOUT the
     * ORDER BY (each caller adds its own cursor-safe or relevance order). Kept private so
     * the two read paths cannot diverge on which rows they consider.
     *
     * @return Builder<ForumSearchDocument>
     */
    private function baseQuery(ForumSearchQuery $query): Builder
    {
        $builder = ForumSearchDocument::query();

        $this->applyTopicJoin(builder: $builder);
        $this->applyScope(builder: $builder, query: $query);
        $this->applyTerm(builder: $builder, term: $query->term);
        $this->applyFacets(builder: $builder, query: $query);
        $this->applyVisibility($builder, $query);

        return $builder;
    }

    /**
     * Join the forum topics table on the document's channel_id (forum_topics.channel_id
     * is the topic PK) and expose the topic's accepted_message_id as a SELECT alias
     * (topic_accepted_message_id). This is the single query-time source for BOTH the ?solved
     * filter and the per-result "accepted answer" badge, so neither goes stale when a topic
     * is solved after its posts were projected — the accept never re-drives the projection.
     *
     * A stale orphan document cannot identify a topic and is excluded. The equality join
     * on channel_id never fans out. The
     * document columns are selected explicitly ({document}.*) so hydration stays on the
     * search-document model and the cursor key remains the DOCUMENT's own columns — the
     * join deliberately does NOT touch the (created_at, message_id) cursor ordering.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyTopicJoin(Builder $builder): void
    {
        $document = (new ForumSearchDocument)->getTable();
        $topics = (new ForumTopic)->getTable();

        $builder
            ->select("{$document}.*")
            ->addSelect("{$topics}.accepted_message_id as topic_accepted_message_id")
            ->addSelect("{$topics}.slug as topic_slug")
            ->join($topics, "{$topics}.channel_id", '=', "{$document}.channel_id");
    }

    /**
     * Narrow the scan to the channels the viewer may see (category-first visibility,
     * resolved upstream by the service): null = unrestricted, an empty list = the viewer
     * may see none (→ empty page). This NEVER widens visibility — it can only restrict
     * the already-forum-scoped documents to the visible subset.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyScope(Builder $builder, ForumSearchQuery $query): void
    {
        if ($query->channelIds === null) {
            return;
        }

        $builder->whereIn((new ForumSearchDocument)->getTable().'.channel_id', $query->channelIds);
    }

    /**
     * Apply the free-text term. On PostgreSQL it is a tsvector match
     * (search_vector @@ plainto_tsquery) that rides the GIN index; on every other driver
     * it degrades to a portable LOWER(body_text) LIKE LOWER(?) ESCAPE '\' substring scan,
     * the same escape/lower discipline core's DatabaseSearchDriver uses. An empty term
     * matches nothing filtered (the whole forum-scoped set), so a facet-only search still
     * works.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyTerm(Builder $builder, string $term): void
    {
        $trimmed = trim($term);

        if ($trimmed === '') {
            return;
        }

        if ($this->driver() === 'pgsql') {
            $builder->whereRaw(
                "search_vector @@ plainto_tsquery('simple', ?)",
                [$trimmed],
            );

            return;
        }

        // A non-backslash escape also works with MySQL's SQL string-literal modes.
        // LOWER(...) keeps the substring fallback case-insensitive across drivers.
        $pattern = '%'.$this->escapeLike($trimmed).'%';

        $builder->whereRaw(
            "LOWER(body_text) LIKE LOWER(?) ESCAPE '!'",
            [$pattern],
        );
    }

    /**
     * Apply the equality/relation facets: category (id), author (id), solved
     * (the topic's accepted_message_id via the query-time topic join) and tag (via the
     * forum_topic_tags pivot on the doc's channel_id). Each is applied only when present,
     * and a facet NEVER changes visibility — it only narrows which posts appear.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyFacets(Builder $builder, ForumSearchQuery $query): void
    {
        $document = (new ForumSearchDocument)->getTable();
        $topics = (new ForumTopic)->getTable();

        // category_id is qualified to the DOCUMENT: the joined chatom_forum_topics also
        // carries a category_id, so an unqualified reference is ambiguous under the topic
        // join. author_id lives only on the document but is qualified for symmetry. Both
        // go through whereIn (a single-value list) with a fully-qualified column so the
        // qualifier is honoured without tripping larastan's model-column check on where().
        // A resolved-to-nothing category/tag slug is ForumSearchQuery::noMatch(), an
        // impossible id never bound as a real column value — category_id/tag_id are
        // typed per the configured id strategy (uuid/ulid/bigint), so comparing the
        // column to a fixed placeholder string would fail as invalid syntax on a
        // strict column type (e.g. Postgres `uuid`) instead of matching zero rows.
        if ($query->categoryId === ForumSearchQuery::noMatch()) {
            $builder->whereRaw('1 = 0');
        } elseif ($query->categoryId !== null) {
            $builder->whereIn("{$document}.category_id", [$query->categoryId]);
        }

        if ($query->authorId instanceof ActorRef) {
            $builder->whereIn("{$document}.author_type", [$query->authorId->type])->whereIn("{$document}.author_id", [$query->authorId->id]);
        }

        // "solved" is derived from the topic's accepted-answer pointer via the LEFT join
        // (added in applyTopicJoin), NOT a stale denormalised column — so a topic solved
        // AFTER its posts were projected is filtered correctly with no re-projection. A
        // LEFT-joined doc whose channel has no topic row has a NULL pointer → treated as
        // not-solved.
        // The accepted post must be shown to the viewer: one deleted, or pending/hidden for a viewer who cannot
        // moderate, does not make the topic solved (the topic payload hides the pointer the same way).
        if ($query->solved !== null) {
            $this->visibility->constrain($builder->getQuery(), SpaceId::from($this->forumSettings->space), $query->viewer,
                new MessageReference($topics, 'accepted_message_id', 'channel_id'),
                $query->solved ? MessageMatch::Visible : MessageMatch::NotVisible);
        }

        if ($query->tagId === ForumSearchQuery::noMatch()) {
            $builder->whereRaw('1 = 0');
        } elseif ($query->tagId !== null) {
            $tagId = $query->tagId;
            $pivot = (new ForumTopicTag)->getTable();

            $builder->whereExists(function (\Illuminate\Database\Query\Builder $sub) use ($pivot, $document, $tagId): void {
                $sub->from($pivot)
                    ->whereColumn("{$pivot}.channel_id", "{$document}.channel_id")
                    ->where("{$pivot}.tag_id", $tagId);
            });
        }
    }

    /** @param Builder<ForumSearchDocument> $builder */
    private function applyVisibility(Builder $builder, ForumSearchQuery $query): void
    {
        $this->visibility->constrain($builder->getQuery(), SpaceId::from($this->forumSettings->space), $query->viewer,
            new MessageReference((new ForumSearchDocument)->getTable(), 'message_id', 'channel_id'));
    }

    /** Current content and viewer-safe accepted badge; the search index is never a content authority.
     * @param  list<ForumSearchDocument>  $rows
     * @return list<ForumSearchDocument>
     */
    private function projectCurrent(array $rows, ForumSearchQuery $query): array
    {
        if ($rows === []) {
            return [];
        }
        $space = SpaceId::from($this->forumSettings->space);
        $snapshots = $this->messages->findMany($space, array_map(static fn ($row): MessageId => MessageId::from((string) $row->message_id), $rows));
        $byId = [];
        foreach ($snapshots as $snapshot) {
            $byId[$snapshot->id->value] = $snapshot;
        }
        $pointers = [];
        foreach ($rows as $row) {
            $channelId = (string) $row->channel_id;
            $messageId = (string) $row->message_id;
            $pointers[$channelId."\0".$messageId] = new MessageReferenceId(ChannelId::from($channelId), MessageId::from($messageId));

            if ($row->getAttribute('topic_accepted_message_id') !== null) {
                $acceptedId = StoredValue::string($row->getAttribute('topic_accepted_message_id'));
                $pointers[$channelId."\0".$acceptedId] = new MessageReferenceId(ChannelId::from($channelId), MessageId::from($acceptedId));
            }
        }
        $visible = [];
        foreach (array_chunk(array_values($pointers), 200) as $chunk) {
            $visible += $this->viewers->visibilityOf($space, $query->viewer, $chunk);
        }
        $current = [];
        foreach ($rows as $row) {
            $snapshot = $byId[(string) $row->message_id] ?? null;

            if ($snapshot === null || ($visible[(string) $row->message_id] ?? null) !== MessageReadVisibility::Visible) {
                continue;
            }
            $row->setAttribute('body_text', $snapshot->body);

            $row->setAttribute('author_type', $snapshot->sender->type);
            $row->setAttribute('author_id', $snapshot->sender->id);
            $pointer = $row->getAttribute('topic_accepted_message_id');

            if ($pointer !== null && ($visible[StoredValue::string($pointer)] ?? null) !== MessageReadVisibility::Visible) {
                $row->setAttribute('topic_accepted_message_id', null);
            }
            $current[] = $row;
        }

        return $current;
    }

    /**
     * Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself instead
     * of acting as a wildcard (mirrors DatabaseSearchDriver::escapeLike).
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * The active connection driver for the search document model, so the term match and
     * relevance availability degrade per driver at query time.
     */
    private function driver(): string
    {
        return (new ForumSearchDocument)->getConnection()->getDriverName();
    }
}
