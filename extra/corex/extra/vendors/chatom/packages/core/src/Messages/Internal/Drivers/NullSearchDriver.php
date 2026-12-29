<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Drivers;

use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Packman\Attributes\Internal;

/**
 * No-op search backend: every query returns an empty result. Unlike storage, search degrades gracefully — a missing
 * index just means "no hits", never a data-integrity lie — so silence is acceptable here.
 */
#[Internal]
final class NullSearchDriver implements SearchDriver
{
    public function search(SearchQuery $query): SearchResult
    {
        return new SearchResult(messageIds: []);
    }
}
