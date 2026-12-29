<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Persistence;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/**
 * Read side of the forum categories. Simple list and slug lookups for the taxonomy
 * read path and for resolving the category a topic is placed in. Opens no
 * transactions and performs no mutations.
 */
#[Internal]
final readonly class ForumCategoryReadRepository
{
    /**
     * The full category tree, ordered for navigation (position then title). The
     * taxonomy is small and read-mostly, so a simple ordered list (no cursor) is
     * the right shape per the existing convention.
     *
     * @return Collection<int, ForumCategory>
     */
    public function all(): Collection
    {
        return ForumCategory::query()
            ->orderBy('position')
            ->orderBy('title')
            ->get();
    }

    /** The category row as committed now, read FOR UPDATE; null when it is gone. */
    public function lockCurrent(ForumCategory $category): ?ForumCategory
    {
        return $category->newQuery()->whereKey($category->getKey())->lockForUpdate()->first();
    }

    /**
     * The category for a public slug, or null when absent — the canonical key used
     * to resolve ?category= and the placement of a new topic.
     */
    public function findBySlug(string $slug): ?ForumCategory
    {
        return ForumCategory::query()->withSlug($slug)->first();
    }

    /**
     * The category for a surrogate id, or null when absent — the existence check
     * behind a category subscription target.
     */
    public function findById(string $id): ?ForumCategory
    {
        $category = new ForumCategory;

        return $category->acceptsChatomKey($id) ? $category->newQuery()->whereKey($id)->first() : null;
    }
}
