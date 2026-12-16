<?php

declare(strict_types=1);

namespace Tests\Support;

final readonly class PointList
{
    /** @param list<array{id:string,title:string,address:string}> $items */
    public function __construct(public array $items) {}

    public function project(): array
    {
        return ['items' => array_map(static fn (array $point) => [
            'id' => $point['id'],
            'title' => $point['title'],
            'address' => $point['address'],
        ], $this->items)];
    }
}
