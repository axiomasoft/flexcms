<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

/**
 * Immutable validated schema execution plan for one physical PostgreSQL connection.
 */
final readonly class SchemaPlan
{
    /**
     * @param  list<array{
     *     scope: string,
     *     lifecycle: string,
     *     connection: string,
     *     setIds: list<string>,
     *     batches: list<list<string>>,
     * }>  $groups
     * @param  list<array{
     *     connection: string,
     *     scope: string,
     *     lifecycle: string,
     *     setId: string,
     *     setVersion: int,
     *     owner: string,
     *     requiresSets: list<string>,
     *     migration: string,
     *     path: string,
     *     sha256: string,
     *     tables: list<string>,
     *     alteredTables: list<string>,
     *     indexes: list<array{name: string, table: string, owner: string}>,
     *     hasTablesFalse: bool,
     * }>  $migrations
     * @param  array<string, string>  $prefixOwners  prefix => owner package
     * @param  array<string, string>  $tableOwners  physical table name => setId
     * @param  list<array{migration: string, setId: string, code: string, message: string, detail?: string}>  $compatibilityIssues
     * @param  array<string, string>  $setDirectories  setId => resolved realpath directory
     * @param  array<string, SchemaCatalogSnapshot>  $intermediateCatalogs  sha256(json(appliedMigrationNames)) => expected snapshot
     * @param  array<string, string>  $indexOwners  physical index name => setId
     */
    public function __construct(
        public string $releaseId,
        public string $profile,
        public string $connection,
        public string $database,
        public string $schemaName,
        public array $groups,
        public array $migrations,
        public array $prefixOwners,
        public array $tableOwners,
        public array $compatibilityIssues,
        public string $planDigest,
        public ?SchemaCatalogSnapshot $previousCatalog = null,
        public ?SchemaCatalogSnapshot $expectedCatalog = null,
        public int $lockTimeoutMs = 10000,
        public int $statementTimeoutMs = 60000,
        public int $advisoryLockNamespace = 64021,
        public array $setDirectories = [],
        public array $intermediateCatalogs = [],
        public array $indexOwners = [],
    ) {}

    /** @return list<string> */
    public function migrationNames(): array
    {
        return array_values(array_map(static fn (array $m): string => $m['migration'], $this->migrations));
    }

    /** @return array<string, string> migration => sha256 */
    public function migrationHashes(): array
    {
        $map = [];
        foreach ($this->migrations as $m) {
            $map[$m['migration']] = $m['sha256'];
        }

        return $map;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'releaseId' => $this->releaseId,
            'profile' => $this->profile,
            'connection' => $this->connection,
            'database' => $this->database,
            'schemaName' => $this->schemaName,
            'planDigest' => $this->planDigest,
            'groups' => $this->groups,
            'migrations' => $this->migrations,
            'prefixOwners' => $this->prefixOwners,
            'tableOwners' => $this->tableOwners,
            'indexOwners' => $this->indexOwners,
            'compatibilityIssues' => $this->compatibilityIssues,
        ];
    }
}
