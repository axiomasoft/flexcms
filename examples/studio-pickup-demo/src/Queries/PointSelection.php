<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

final readonly class PointSelection
{
    /**
     * @param  list<string>  $closedFields  Fields explicitly closed/hidden by policy (excluded even from old snapshots)
     */
    public function __construct(
        public string $cityId,
        public int $limit = 12,
        public ?string $afterId = null,
        public int $readerVersion = 2,
        public RecordSnapshot|ConfirmedSnapshot|null $snapshot = null,
        public array $closedFields = [],
    ) {}
}
