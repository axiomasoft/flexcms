<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database\Sql;

final readonly class SqlColumnMutation
{
    /** @param list<string> $columns */
    public function __construct(
        public ?string $schema,
        public string $table,
        public array $columns,
    ) {}

    public function qualified(): string
    {
        return $this->schema !== null ? $this->schema.'.'.$this->table : $this->table;
    }
}
