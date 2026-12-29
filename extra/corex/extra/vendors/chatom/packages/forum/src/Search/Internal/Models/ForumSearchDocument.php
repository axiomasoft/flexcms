<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * The DENORMALISED forum search index — one row per forum post in
 * `chatom_forum_search_document`, keyed by message_id. It is a projection, NOT a
 * source of truth: ProjectSearchDocument writes the row in the domain transaction;
 * ForumSearchRebuilder repairs it from authoritative owner snapshots. Deletes roll
 * back with their source. Read hydration still enforces current viewer visibility.
 *
 * body_text is the portable match column (LIKE on sqlite/mysql, and the source of the
 * pgsql tsvector). The facet columns (channel_id, category_id, author_id) ride alongside
 * so a search is one scan with the facets present — no per-result join. The
 * "solved"/accepted state is NOT stored here; it is a query-time LEFT JOIN to
 * chatom_forum_topics in the read repository, so it never goes stale.
 *
 * @property int|string $message_id
 * @property int|string $channel_id
 * @property int|string|null $category_id
 * @property string $author_type
 * @property string $author_id
 * @property int|string|null $topic_accepted_message_id
 * @property string $body_text
 * @property Carbon|null $created_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumSearchDocument extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'search_document';

    protected $primaryKey = 'message_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * The projection owns every column; created_at is stamped explicitly from the
     * post, never by Eloquent's timestamp maintenance (there is no updated_at column).
     */
    public $timestamps = false;

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to the documents of a single forum-topic channel — the forum-scope
     * predicate every search read builds atop so a search never leaks across channels.
     *
     * @param  Builder<ForumSearchDocument>  $query
     * @return Builder<ForumSearchDocument>
     */
    public function scopeInChannel(Builder $query, string $channelId): Builder
    {
        return $query->where('channel_id', $channelId);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
