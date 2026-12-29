<?php

declare(strict_types=1);

namespace Chatom\Http\Resources;

use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Http\Internal\Resources\ProjectedCursorPaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CursorResourceCollection extends AnonymousResourceCollection
{
    /**
     * @param  Collection<*, *>|CursorPaginator<*, *>|array<array-key, mixed>|null  $resource
     * @param  class-string<JsonResource>  $collects
     */
    public function __construct(mixed $resource, mixed $collects)
    {
        // Laravel's mapInto passes the collection key as a second constructor
        // argument. Resource constructors reserve that position for viewer state.
        // Collection::map passes the key. One parameter makes PHP throw, and Arr::map retries.
        $wrap = static fn (mixed $item, mixed $key): JsonResource => $item instanceof $collects ? $item : new $collects($item);

        if ($resource instanceof CursorPaginator) {
            $resource = new ProjectedCursorPaginator($resource, $resource->getCollection()->map($wrap));
        } else {
            $resource = ($resource instanceof Collection ? $resource : collect($resource))->map($wrap);
        }
        parent::__construct($resource, $collects);
    }

    /**
     * @param  CursorPaginator<int, *>  $source
     * @param  class-string<JsonResource>  $collects
     * @param  array<int, object>  $views
     */
    public static function project(CursorPaginator $source, string $collects, array $views): self
    {
        return new self(new ProjectedCursorPaginator($source, collect($views)), $collects);
    }

    /**
     * @param  array<string, mixed>  $default
     * @return array<string, mixed>
     */
    public function paginationInformation(mixed $request, mixed $paginated, array $default): array
    {
        $scope = $request instanceof Request
            ? $request->attributes->get('chatom_cursor_scope')
            : null;

        if (! is_string($scope) || $scope === '') {
            return $default;
        }

        $meta = is_array($default['meta'] ?? null) ? $default['meta'] : [];
        $nextRaw = $meta['next_cursor'] ?? null;
        $prevRaw = $meta['prev_cursor'] ?? null;
        $next = is_string($nextRaw) ? HistoryCursor::wrap($scope, $nextRaw) : null;
        $prev = is_string($prevRaw) ? HistoryCursor::wrap($scope, $prevRaw) : null;

        // Laravel's links carry the raw seek token, which the API rejects. Rebuild
        // them from the request URL so filters and limit survive, with the signed cursor.
        $links = is_array($default['links'] ?? null) ? $default['links'] : [];
        $links['prev'] = $prev === null ? null : $request->fullUrlWithQuery(['cursor' => $prev]);
        $links['next'] = $next === null ? null : $request->fullUrlWithQuery(['cursor' => $next]);

        return [
            'links' => $links,
            'meta' => array_merge($meta, [
                'cursor' => $next,
                'next_cursor' => $next,
                'prev_cursor' => $prev,
            ]),
        ];
    }
}
