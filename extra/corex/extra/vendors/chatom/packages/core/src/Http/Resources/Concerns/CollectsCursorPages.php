<?php

declare(strict_types=1);

namespace Chatom\Http\Resources\Concerns;

use Chatom\Http\Resources\CursorResourceCollection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use UnexpectedValueException;

/**
 * Routes a resource's collections through CursorResourceCollection so list
 * endpoints emit signed, list-scoped `meta.cursor` / `next_cursor` / `prev_cursor`.
 * Every resource that serves a cursor-paginated list must use it: clients echo
 * those values back and unsigned cursors are rejected.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait CollectsCursorPages
{
    /**
     * @param  mixed  $resource
     */
    public static function collection($resource): CursorResourceCollection
    {
        if (! $resource instanceof CursorPaginator && ! $resource instanceof Collection && ! is_array($resource) && $resource !== null) {
            throw new UnexpectedValueException('Expected a collection or cursor page.');
        }

        return new CursorResourceCollection($resource, static::class);
    }

    /**
     * @param  CursorPaginator<int, *>  $source
     * @param  list<object>  $views
     */
    public static function collectionFromPage(CursorPaginator $source, array $views): CursorResourceCollection
    {
        return CursorResourceCollection::project($source, static::class, $views);
    }
}
