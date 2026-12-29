<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Packman\Attributes\Internal;

/**
 * One capture window: statements the application issued, not a budget.
 *
 * @phpstan-type QueryRow array{sql: string, bindings: list<mixed>, time_ms: float}
 */
#[Internal]
final readonly class QueryTrace
{
    /**
     * @param  list<QueryRow>  $queries
     */
    public function __construct(
        public array $queries,
    ) {}

    public function count(): int
    {
        return count($this->queries);
    }

    public function sqlBlob(): string
    {
        return strtolower(implode("\n", array_map(
            static fn (array $row): string => $row['sql'],
            $this->queries,
        )));
    }

    /**
     * @return list<QueryRow>
     */
    public function selects(): array
    {
        return array_values(array_filter(
            $this->queries,
            // A union of parenthesised selects starts with `(`.
            static fn (array $row): bool => str_starts_with(ltrim(strtolower($row['sql']), " \t\n\r\0\x0B("), 'select'),
        ));
    }
}
