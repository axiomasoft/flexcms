<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

/**
 * Immutable execution report returned by ApplySchema::handle().
 */
final readonly class SchemaReport
{
    /**
     * @param  list<string>  $applied
     * @param  list<string>  $alreadyApplied
     * @param  list<array<string, mixed>>  $groupTraces
     * @param  list<string>  $sqlLog  Sanitized DDL/journal SQL statements without user data
     */
    public function __construct(
        public string $releaseId,
        public string $profile,
        public string $connection,
        public string $database,
        public string $planDigest,
        public array $applied,
        public array $alreadyApplied,
        public array $groupTraces,
        public array $sqlLog,
        public SchemaDiff $diff,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'releaseId' => $this->releaseId,
            'profile' => $this->profile,
            'connection' => $this->connection,
            'database' => $this->database,
            'planDigest' => $this->planDigest,
            'applied' => $this->applied,
            'alreadyApplied' => $this->alreadyApplied,
            'groupTraces' => $this->groupTraces,
            'sqlLog' => $this->sqlLog,
            'diff' => $this->diff->toArray(),
        ];
    }
}
