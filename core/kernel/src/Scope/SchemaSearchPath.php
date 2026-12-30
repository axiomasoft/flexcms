<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Scope;

use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use Stringable;

/**
 * Validated PostgreSQL search_path rejecting control characters and system schemas,
 * while pinning pg_temp strictly last to prevent temporary-object shadowing.
 */
final readonly class SchemaSearchPath implements Stringable
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/D';

    /**
     * @param  non-empty-list<string>  $schemas
     */
    private function __construct(
        public array $schemas,
    ) {}

    /**
     * @param  self|string|list<string>  $value
     */
    public static function from(self|string|array $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return new self(self::validateSegments(self::parseSegments($value)));
    }

    /**
     * @return non-empty-list<string>
     */
    public function schemas(): array
    {
        return $this->schemas;
    }

    public function toSetConfigValue(): string
    {
        return implode(', ', $this->schemas);
    }

    public function toSqlIdentifiers(?PDO $pdo = null): string
    {
        $usePgsqlEscaper = $pdo instanceof Pgsql;

        return implode(', ', array_map(
            static fn (string $schema): string => $usePgsqlEscaper
                ? $pdo->escapeIdentifier($schema)
                : '"'.str_replace('"', '""', $schema).'"',
            $this->schemas,
        ));
    }

    public function equals(self $other): bool
    {
        return $this->schemas === $other->schemas;
    }

    public function __toString(): string
    {
        return $this->toSetConfigValue();
    }

    /**
     * @param  string|array<mixed>  $value
     * @return list<string>
     */
    private static function parseSegments(string|array $value): array
    {
        if (is_string($value)) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('PostgreSQL search_path cannot contain control characters.');
            }

            if (trim($value) === '') {
                throw new InvalidArgumentException('PostgreSQL search_path cannot be empty.');
            }

            return array_map(
                static fn (string $segment): string => trim($segment, ' '),
                explode(',', $value),
            );
        }

        if ($value === [] || ! array_is_list($value)) {
            throw new InvalidArgumentException('PostgreSQL search_path must be a non-empty list of schema identifiers.');
        }

        $segments = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException('PostgreSQL search_path entries must be strings.');
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $item) === 1) {
                throw new InvalidArgumentException('PostgreSQL search_path cannot contain control characters.');
            }
            $segments[] = trim($item, ' ');
        }

        return $segments;
    }

    /**
     * @param  list<string>  $segments
     * @return non-empty-list<string>
     */
    private static function validateSegments(array $segments): array
    {
        if ($segments === []) {
            throw new InvalidArgumentException('PostgreSQL search_path cannot be empty.');
        }

        $seen = [];
        $lastIndex = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            if (preg_match(self::IDENTIFIER_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid PostgreSQL schema identifier "%s".', $segment));
            }

            if (isset($seen[$segment])) {
                throw new InvalidArgumentException(sprintf('Duplicate schema "%s" in PostgreSQL search_path.', $segment));
            }

            if ($segment === 'information_schema' || (str_starts_with($segment, 'pg_') && $segment !== 'pg_temp')) {
                throw new InvalidArgumentException(sprintf('Forbidden system schema "%s" in PostgreSQL search_path.', $segment));
            }

            if ($segment === 'pg_temp' && $index !== $lastIndex) {
                throw new InvalidArgumentException('PostgreSQL search_path must place pg_temp strictly last.');
            }

            $seen[$segment] = true;
        }

        if ($segments === ['pg_temp']) {
            throw new InvalidArgumentException('PostgreSQL search_path must include at least one non-temporary schema.');
        }

        if ($segments[$lastIndex] !== 'pg_temp') {
            $segments[] = 'pg_temp';
        }

        return $segments;
    }
}
