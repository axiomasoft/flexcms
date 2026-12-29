<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Http\Requests;

use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Http\Requests\ChatomFormRequest;
use Packman\Attributes\Internal;

/**
 * Validates the forum search query string before it reaches ForumSearchController. All
 * inputs are optional GET params: q (the free-text term), the category/tag/author facet
 * selectors, solved (the accepted-answer facet) and sort. Facet slugs are RESOLVED to ids
 * in the controller (an unknown slug yields an empty page, not a 422), so this request
 * only shapes/normalises the raw input — it makes no data-existence decision.
 */
#[Internal]
final class SearchRequest extends ChatomFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:128'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:128'],
            'author' => ['sometimes', 'nullable', 'string', 'max:128'],
            'solved' => ['sometimes', 'nullable', 'boolean'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    /**
     * The free-text term, trimmed to a string (empty when absent — a facet-only search is
     * valid).
     */
    public function term(): string
    {
        $term = $this->validated('q');

        return is_string($term) ? trim($term) : '';
    }

    /**
     * The ?category=<slug> facet selector, or null when absent.
     */
    public function categorySlug(): ?string
    {
        $slug = $this->validated('category');

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * The ?tag=<slug> facet selector, or null when absent.
     */
    public function tagSlug(): ?string
    {
        $slug = $this->validated('tag');

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * The ?author=<id> facet selector (an actor identifier), or null when absent. Matched
     * directly against the denormalised author_id, so no slug resolution is needed.
     */
    public function authorId(): ?string
    {
        $author = $this->validated('author');

        return is_string($author) && $author !== '' ? $author : null;
    }

    /**
     * The ?solved= accepted-answer facet: true (solved), false (unsolved), or null when
     * the facet is absent (both).
     */
    public function solved(): ?bool
    {
        if (! $this->has('solved') || $this->validated('solved') === null) {
            return null;
        }

        return $this->boolean('solved');
    }

    /**
     * The ?sort= mode, defaulting to the cursor-safe recent when absent/unknown.
     */
    public function sort(): ForumSearchSort
    {
        $sort = $this->validated('sort');

        return ForumSearchSort::fromRequest(is_string($sort) ? $sort : null);
    }
}
