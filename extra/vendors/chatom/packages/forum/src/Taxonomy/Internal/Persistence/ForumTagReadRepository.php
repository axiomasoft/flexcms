<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Persistence;

use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/**
 * Read side of the forum tags. Simple list, slug and id-set lookups for the taxonomy
 * read path and for resolving the tags applied to a topic. Opens no transactions and
 * performs no mutations.
 */
#[Internal]
final readonly class ForumTagReadRepository
{
    /**
     * The tags with these keys as committed now, read FOR UPDATE in key order (so concurrent creates lock them alike).
     *
     * @param  array<array-key, mixed>  $ids
     * @return Collection<int, ForumTag>
     */
    public function lockInKeyOrder(array $ids): Collection
    {
        return ForumTag::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * The full tag list, ordered by title — the small, read-mostly taxonomy behind
     * GET /forum/tags (simple list per existing convention).
     *
     * @return Collection<int, ForumTag>
     */
    public function all(): Collection
    {
        return ForumTag::query()->orderBy('title')->get();
    }

    /**
     * The tag for a public slug, or null when absent — the canonical key used to
     * resolve ?tag= on the topic list.
     */
    public function findBySlug(string $slug): ?ForumTag
    {
        return ForumTag::query()->withSlug($slug)->first();
    }

    /**
     * Resolve a set of tags by their public slugs in one query — the requested tags
     * for a topic, fetched together so the restricted-tag gate and the
     * required/min/max/exclusive rule check run without an N+1. Unknown slugs simply
     * do not appear in the result, which the caller treats as a 422 (a requested tag
     * does not exist).
     *
     * @param  array<int, string>  $slugs
     * @return Collection<int, ForumTag>
     */
    public function findBySlugs(array $slugs): Collection
    {
        if ($slugs === []) {
            return new Collection;
        }

        return ForumTag::query()->whereIn('slug', $slugs)->get();
    }

    /**
     * The tag for a surrogate id, or null when absent — the existence check behind a
     * tag subscription target.
     */
    public function findById(string $id): ?ForumTag
    {
        $tag = new ForumTag;

        return $tag->acceptsChatomKey($id) ? $tag->newQuery()->whereKey($id)->first() : null;
    }
}
