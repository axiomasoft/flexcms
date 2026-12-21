<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

/**
 * Verified release/host policy governing PlanSchema, CompareSchema, and ApplySchema.
 */
final readonly class SchemaPolicy
{
    /**
     * @param  string  $releaseId  Release or candidate identifier
     * @param  string  $profile  Host profile: cms | store | studio
     * @param  string  $expectedDatabase  Expected PostgreSQL current_database() for this connection
     * @param  list<string>  $allowedSetIds  Explicit allowlist of permitted SchemaSet IDs for this profile
     * @param  array<string, string>  $trustedRoots  package => absolute trusted root directory
     * @param  array<string, string>  $ownerPrefixes  owner package => 2..3-char lowercase table prefix (e.g. 'studio/pickup' => 'cst')
     * @param  array<string, string>  $frozenMigrationHashes  already-applied migration name => expected SHA-256
     * @param  array<string, list<string>>  $packageTablePrefixes  package => list of allowed physical table prefixes (e.g. 'axiomasoft/corex-media' => ['med_'])
     * @param  ?SchemaCatalogSnapshot  $expectedCatalog  Optional expected post-migration catalog snapshot
     * @param  ?SchemaCatalogSnapshot  $previousCatalog  Optional clean previous catalog snapshot for compatibility comparison
     * @param  bool  $enforceCompatibleExpansionOnly  Reject destructive / NOT NULL / type changes in expansion phase
     * @param  int  $lockTimeoutMs  PostgreSQL lock_timeout in milliseconds
     * @param  int  $statementTimeoutMs  PostgreSQL statement_timeout in milliseconds
     * @param  int  $advisoryLockNamespace  First 32-bit key for pg_advisory_xact_lock(ns, key)
     * @param  string  $schemaName  PostgreSQL schema name (default 'public')
     * @param  array<string, array<string, mixed>>  $expectedSets  setId => approved release manifest metadata & migrations
     * @param  array<string, SchemaCatalogSnapshot>  $intermediateCatalogs  sha256(json(appliedMigrationNames)) => expected snapshot
     */
    public function __construct(
        public string $releaseId,
        public string $profile,
        public string $expectedDatabase,
        public array $allowedSetIds,
        public array $trustedRoots = [],
        public array $ownerPrefixes = [],
        public array $frozenMigrationHashes = [],
        public array $packageTablePrefixes = [],
        public ?SchemaCatalogSnapshot $expectedCatalog = null,
        public ?SchemaCatalogSnapshot $previousCatalog = null,
        public bool $enforceCompatibleExpansionOnly = true,
        public int $lockTimeoutMs = 10000,
        public int $statementTimeoutMs = 60000,
        public int $advisoryLockNamespace = 64021,
        public string $schemaName = 'public',
        public array $expectedSets = [],
        public array $intermediateCatalogs = [],
    ) {}
}
