<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

final readonly class SavedViewPreset
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $columns
     */
    public function __construct(
        public string $id,
        public string $resource,
        public string $label,
        public array $filters = [],
        public array $columns = [],
        public ?string $defaultSort = null,
    ) {}
}
