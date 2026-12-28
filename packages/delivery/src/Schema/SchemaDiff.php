<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

/**
 * Read-only comparison result returned by CompareSchema::handle().
 */
final readonly class SchemaDiff
{
    public const string STATE_BEFORE_CLEAN = 'before_clean';

    public const string STATE_APPLIED_CLEAN = 'applied_clean';

    public const string STATE_JOURNAL_WITHOUT_SCHEMA = 'journal_without_schema';

    public const string STATE_SCHEMA_WITHOUT_JOURNAL = 'schema_without_journal';

    public const string STATE_STRUCTURE_MISMATCH = 'structure_mismatch';

    public const string STATE_PARTIAL_PREFIX = 'partial_prefix';

    public const string STATE_BASELINE_MISSING = 'baseline_missing';

    /**
     * @param  list<array<string, mixed>>  $missing
     * @param  list<array<string, mixed>>  $extra
     * @param  list<array<string, mixed>>  $changed
     * @param  list<array<string, mixed>>  $ownerMismatch
     * @param  list<string>  $journalApplied
     * @param  list<string>  $journalPending
     * @param  list<string>  $journalUnknown
     * @param  list<string>  $journalDuplicates
     * @param  ?array<string, mixed>  $firstDifference
     */
    public function __construct(
        public bool $matches,
        public string $state,
        public string $connection,
        public string $database,
        public string $schema,
        public string $actualDigest,
        public ?string $expectedDigest,
        public array $missing,
        public array $extra,
        public array $changed,
        public array $ownerMismatch,
        public array $journalApplied,
        public array $journalPending,
        public array $journalUnknown,
        public array $journalDuplicates,
        public ?array $firstDifference,
        public SchemaCatalogSnapshot $snapshot,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'matches' => $this->matches,
            'state' => $this->state,
            'connection' => $this->connection,
            'database' => $this->database,
            'schema' => $this->schema,
            'actualDigest' => $this->actualDigest,
            'expectedDigest' => $this->expectedDigest,
            'missing' => $this->missing,
            'extra' => $this->extra,
            'changed' => $this->changed,
            'ownerMismatch' => $this->ownerMismatch,
            'journalApplied' => $this->journalApplied,
            'journalPending' => $this->journalPending,
            'journalUnknown' => $this->journalUnknown,
            'journalDuplicates' => $this->journalDuplicates,
            'firstDifference' => $this->firstDifference,
            'snapshot' => $this->snapshot->toArray(),
        ];
    }
}
