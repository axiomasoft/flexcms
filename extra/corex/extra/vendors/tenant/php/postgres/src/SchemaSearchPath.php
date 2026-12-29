<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use Packman\Attributes\Api;
use PDO;
use Stringable;
use Throwable;

/**
 * Validated PostgreSQL search_path value object rejecting control characters and pinning pg_temp strictly last.
 */
#[Api(since: '1.0')]
final readonly class SchemaSearchPath implements Stringable
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/D';

    /** @param non-empty-list<string> $schemas */
    private function __construct(
        public array $schemas,
    ) {}

    public static function default(): self
    {
        return new self(['public', 'pg_temp']);
    }

    /**
     * @param  self|string|list<string>|null  $value
     */
    public static function from(self|string|array|null $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value === null) {
            return self::default();
        }

        return new self(self::validateSegments(self::parseSegments($value)));
    }

    /** @return list<string> */
    private static function parseSegments(mixed $value): array
    {
        if (is_string($value)) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('PostgreSQL search_path cannot contain control characters.');
            }

            $rawSegments = explode(',', $value);

            return array_map(static fn (string $segment): string => trim($segment, ' '), $rawSegments);
        }

        if (! is_array($value) || ! array_is_list($value) || $value === []) {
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
            $segments[] = $item;
        }

        return $segments;
    }

    /** @return non-empty-list<string> */
    public function schemas(): array
    {
        return $this->schemas;
    }

    public function toString(): string
    {
        return implode(', ', $this->schemas);
    }

    public function toSqlIdentifiers(): string
    {
        return implode(', ', array_map(
            static fn (string $schema): string => '"'.$schema.'"',
            $this->schemas,
        ));
    }

    public function toSetSql(): string
    {
        return 'SET search_path TO '.$this->toSqlIdentifiers();
    }

    public function apply(PDO|Connection $connection): void
    {
        $sql = $this->toSetSql();
        if ($connection instanceof PDO) {
            $connection->exec($sql);

            return;
        }

        $connection->statement($sql);
    }

    public static function reset(PDO|Connection $connection): void
    {
        if ($connection instanceof PDO) {
            $connection->exec('RESET search_path');

            return;
        }

        $connection->statement('RESET search_path');
    }

    /**
     * Best-effort reset for cleanup paths: the connection is discarded right after, so a failed
     * reset must not mask the original outcome.
     */
    public static function resetQuietly(PDO|Connection $connection): void
    {
        try {
            self::reset($connection);
        } catch (Throwable) {
        }
    }

    public function __toString(): string
    {
        return $this->toString();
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
