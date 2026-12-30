<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use Closure;
use PDO;
use RuntimeException;

final readonly class PostgresCatalog implements DatabaseCatalog
{
    /** @param Closure(): PDO $connection */
    public function __construct(private string $databaseHost, private Closure $connection) {}

    public function host(): string
    {
        return $this->databaseHost;
    }

    public function pdo(): PDO
    {
        return ($this->connection)();
    }

    public function ownership(string $database): ?array
    {
        $statement = $this->pdo()->prepare(<<<'SQL'
            SELECT oid, pg_catalog.shobj_description(oid, 'pg_database') AS comment
              FROM pg_catalog.pg_database WHERE datname = ?
            SQL);
        if ($statement === false || ! $statement->execute([$database])) {
            throw new RuntimeException('Cannot read PostgreSQL database ownership.');
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            return null;
        }
        $rawOid = $row['oid'] ?? null;
        $oid = is_int($rawOid) ? $rawOid : (is_string($rawOid) && is_numeric($rawOid) ? (int) $rawOid : 0);

        return ['oid' => $oid, 'comment' => is_string($row['comment'] ?? null) ? $row['comment'] : null];
    }
}
