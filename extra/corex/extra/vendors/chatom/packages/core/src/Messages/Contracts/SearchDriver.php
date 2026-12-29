<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Full-text search over message bodies of one channel in one space. The driver answers with ids only and does not
 * depend on Eloquent models: core reads the rows in the query's space and shows only those the viewer may see, so an
 * id of another space, a stale index entry or a withheld message never reaches a response. The database driver is the
 * default; an external engine keeps its own index outside this contract.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SearchDriver
{
    public function search(SearchQuery $query): SearchResult;
}
