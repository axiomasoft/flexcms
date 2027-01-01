<?php

declare(strict_types=1);

namespace App\Composition\Search;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\PublishedSearchDocument;
use Flex\Publication\Search\PublishedPageSearchProjector;
use Flex\Search\Data\ScopedSearchDocument;

/** Search consumes the same active-release snapshot as the built-in public search. */
final readonly class PublishedPageSearch
{
    public function __construct(private PublishedPageSearchProjector $pages) {}

    /** @return iterable<ScopedSearchDocument> */
    public function documents(ExecutionContext $context, ?string $locale = null): iterable
    {
        foreach ($this->pages->projectActiveRelease($context, $locale) as $page) {
            yield self::document($page);
        }
    }

    public static function document(PublishedSearchDocument $page): ScopedSearchDocument
    {
        // Keep the search boundary independent of colliding fields in the free-form payload.
        return new ScopedSearchDocument(
            id: $page->id,
            scopeId: $page->scopeId,
            locale: $page->locale,
            visibility: $page->visibility,
            payload: $page->payload,
        );
    }
}
