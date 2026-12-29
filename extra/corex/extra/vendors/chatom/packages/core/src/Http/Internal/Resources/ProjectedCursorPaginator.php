<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Resources;

use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * Preserve source cursor coordinates when its rows become immutable views.
 *
 * @template TKey of array-key
 * @template T
 *
 * @extends CursorPaginator<TKey, T>
 */
#[Internal]
final class ProjectedCursorPaginator extends CursorPaginator
{
    private readonly ?Cursor $next;

    private readonly ?Cursor $previous;

    /**
     * @param  CursorPaginator<*, *>  $source
     * @param  Collection<TKey, T>  $items
     */
    public function __construct(CursorPaginator $source, Collection $items)
    {
        $this->next = $source->nextCursor();
        $this->previous = $source->previousCursor();
        parent::__construct([], $source->perPage(), $source->cursor(), $source->getOptions());
        $this->hasMore = $source->hasMorePages();
        $this->setCollection($items);
    }

    public function nextCursor(): ?Cursor
    {
        return $this->next;
    }

    public function previousCursor(): ?Cursor
    {
        return $this->previous;
    }
}
