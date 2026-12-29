<?php

declare(strict_types=1);

namespace Chatom\Support\Internal\Views;

use Chatom\Support\Data\Page;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

#[Internal]
final class PageMapper
{
    /**
     * @template TModel of object
     * @template TView of object
     *
     * @param  CursorPaginator<int, TModel>  $paginator
     * @param  callable(TModel): TView  $map
     * @return Page<TView>
     */
    public static function fromCursor(CursorPaginator $paginator, callable $map): Page
    {
        return new Page(
            items: array_values(array_map($map, $paginator->items())),
            nextCursor: $paginator->nextCursor()?->encode(),
        );
    }
}
