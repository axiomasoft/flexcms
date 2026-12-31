<?php

declare(strict_types=1);

namespace Flex\Search\Internal\Postgres;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** @internal Dynamic identifiers come from the validated schema; user text stays bound. */
#[Internal]
final readonly class SearchTextExpression implements Expression
{
    /** @param non-empty-list<string> $columns */
    public function __construct(private array $columns, private string $configuration)
    {
        if (! in_array($configuration, ['simple', 'english'], true)) {
            throw new InvalidArgumentException('PostgreSQL text search configuration is not allowlisted.');
        }
    }

    /** @param non-empty-list<string> $columns */
    public static function vectorSql(array $columns, string $configuration, Grammar $grammar): string
    {
        if (! in_array($configuration, ['simple', 'english'], true)) {
            throw new InvalidArgumentException('PostgreSQL text search configuration is not allowlisted.');
        }
        $parts = array_map(
            static fn (string $column): string => 'COALESCE('.$grammar->wrap($column).", '')",
            $columns,
        );

        return "to_tsvector('{$configuration}'::regconfig, ".implode(" || ' ' || ", $parts).')';
    }

    public function getValue(Grammar $grammar): string
    {
        return self::vectorSql($this->columns, $this->configuration, $grammar).' @@ websearch_to_tsquery(?::regconfig, ?)';
    }
}
